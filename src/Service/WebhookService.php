<?php

declare(strict_types=1);

namespace ShopwareWebhookConnector\Service;

use Psr\Log\LoggerInterface;
use ShopwareWebhookConnector\MessageQueue\WebhookMessage;
use ShopwareWebhookConnector\Preset\CustomPreset;
use ShopwareWebhookConnector\Preset\ERPNextPreset;
use ShopwareWebhookConnector\Preset\N8nPreset;
use ShopwareWebhookConnector\Preset\PresetInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class WebhookService
{
    private const CONFIG_PREFIX = 'ShopwareWebhookConnector.config.';

    /** Antwort-Bodies des Zielsystems werden im Log auf diese Länge gekürzt. */
    private const MAX_LOGGED_RESPONSE_LENGTH = 500;

    private const DEFAULT_TIMEOUT_SECONDS = 30;
    private const MAX_TIMEOUT_SECONDS = 120;

    /**
     * Wartezeit in Sekunden vor jedem Nachversuch (zusammen rund 22 Stunden).
     * Die erste muss über 60 s liegen: Der ERPNext-Empfänger merkt sich eine
     * Ereignis-ID so lange und würde einen früheren Nachversuch verwerfen.
     */
    private const RETRY_DELAYS = [120, 600, 3600, 10800, 21600, 43200];

    /**
     * Zuordnung Event-Typ → Konfigurationsschlüssel (config.xml, Karte "Aktivierte Events").
     * Unbekannte Event-Typen werden nicht gesendet.
     */
    private const EVENT_CONFIG_KEYS = [
        'order.placed' => 'eventOrderPlaced',
        'order.updated' => 'eventOrderUpdated',
        'order.state.changed' => 'eventOrderStateChanged',
        'order_transaction.state.changed' => 'eventTransactionStateChanged',
        'customer.written' => 'eventCustomerWritten',
    ];

    /** Hosts, für die ausnahmsweise unverschlüsseltes http erlaubt ist (lokale Entwicklung). */
    private const PLAIN_HTTP_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    /** @var array<string, PresetInterface> */
    private array $presets;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly SystemConfigService $systemConfigService,
        private readonly LoggerInterface $logger,
        private readonly ?MessageBusInterface $messageBus = null
    ) {
        $this->presets = [
            'erpnext' => new ERPNextPreset(),
            'n8n' => new N8nPreset(),
            'custom' => new CustomPreset(),
        ];
    }

    /**
     * Send a webhook for the given event.
     *
     * Standard: Die Zustellung wird in die Message Queue gestellt und vom Worker
     * erledigt, damit Checkout/Login nicht auf das Zielsystem warten müssen.
     * Ist "Asynchron senden" deaktiviert, erfolgt genau ein Zustellversuch
     * synchron im laufenden Request (ohne Wiederholungen).
     *
     * Wirft nie: Ein Webhook-Problem darf Checkout, Login und Statuswechsel nicht stören.
     *
     * @param string $eventType The event type (e.g., 'order.placed')
     * @param array<string, mixed> $data The event data
     * @param string|null $salesChannelId Optional sales channel ID for config lookup
     */
    public function sendWebhook(string $eventType, array $data, ?string $salesChannelId = null): void
    {
        try {
            if (!$this->isEventEnabled($eventType, $salesChannelId)) {
                return;
            }

            $message = new WebhookMessage($eventType, $data, $salesChannelId, Uuid::randomHex());

            if ($this->isAsync($salesChannelId) && $this->messageBus !== null) {
                $this->messageBus->dispatch($message);
                return;
            }

            // Synchron: genau ein Versuch, damit der Kundenrequest nicht blockiert
            $this->send($message);
        } catch (\Throwable $e) {
            $this->logger->error('Webhook could not be sent', [
                'event' => $eventType,
                'orderNumber' => $data['orderNumber'] ?? null,
                'error' => $this->truncate($e->getMessage()),
            ]);
        }
    }

    /**
     * Zustellung im Queue-Worker. Scheitert sie, kommt dieselbe Nachricht mit
     * Wartezeit erneut in die Queue, der Worker bleibt dabei frei. Nach dem letzten
     * Nachversuch landet sie in der Fehler-Queue (messenger:failed:retry).
     */
    public function deliver(WebhookMessage $message): void
    {
        try {
            $this->send($message);
        } catch (\Throwable $e) {
            $delay = self::RETRY_DELAYS[$message->getAttempt()] ?? null;
            $context = [
                'event' => $message->getEventType(),
                'orderNumber' => $message->getData()['orderNumber'] ?? null,
                'attempt' => $message->getAttempt() + 1,
                'error' => $this->truncate($e->getMessage()),
            ];

            if ($delay === null || $this->messageBus === null) {
                $this->logger->error('Webhook failed after all retries', $context);
                throw new UnrecoverableMessageHandlingException('Webhook failed after all retries', 0, $e);
            }

            $this->logger->warning('Webhook failed, will be retried', $context + ['retryInSeconds' => $delay]);
            $this->messageBus->dispatch($message->nextAttempt(), [new DelayStamp($delay * 1000)]);
        }
    }

    /**
     * Genau ein Zustellversuch. Wirft bei Netzfehler und jeder Antwort außer 2xx.
     */
    private function send(WebhookMessage $message): void
    {
        $eventType = $message->getEventType();
        $salesChannelId = $message->getSalesChannelId();
        $webhookUrl = $this->getConfig('webhookUrl', $salesChannelId);

        if (!\is_string($webhookUrl) || trim($webhookUrl) === '') {
            $this->logger->warning('Webhook URL is not configured');
            return;
        }

        if (!$this->isUrlAllowed($webhookUrl)) {
            $this->logger->error('Webhook URL rejected: only https:// is allowed (http only for localhost)', [
                'event' => $eventType,
            ]);
            return;
        }

        $webhookSecret = $this->getConfig('webhookSecret', $salesChannelId);
        $presetName = $this->getConfig('preset', $salesChannelId) ?? 'erpnext';
        $timeout = $this->getTimeout($salesChannelId);

        $preset = $this->getPreset(\is_string($presetName) ? $presetName : 'erpnext');
        $payload = json_encode($preset->buildPayload($eventType, $message->getData()), \JSON_THROW_ON_ERROR);

        $headers = array_merge(
            [
                'Content-Type' => 'application/json',
                // Eindeutig je Ereignis und gleich bei Nachversuchen: So erkennt der Empfänger echte Duplikate
                'sw-context-message-id' => $message->getMessageId() ?? Uuid::randomHex(),
            ],
            $preset->getHeaders($payload, \is_string($webhookSecret) ? $webhookSecret : '')
        );

        $response = $this->httpClient->request('POST', trim($webhookUrl), [
            'headers' => $headers,
            'body' => $payload,
            'timeout' => $timeout,
            'max_duration' => $timeout * 2,
        ]);

        $statusCode = $response->getStatusCode();

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new \RuntimeException('HTTP ' . $statusCode . ': ' . $this->truncate($response->getContent(false)));
        }

        $this->logger->info('Webhook sent successfully', [
            'event' => $eventType,
            'status' => $statusCode,
            'attempt' => $message->getAttempt() + 1,
        ]);
    }

    /**
     * Check if a specific event type is enabled (Karte "Aktivierte Events" in der Plugin-Konfiguration).
     * Nicht gesetzte Werte gelten als aktiviert (entspricht den defaultValues in config.xml).
     */
    private function isEventEnabled(string $eventType, ?string $salesChannelId): bool
    {
        $configKey = self::EVENT_CONFIG_KEYS[$eventType] ?? null;

        if ($configKey === null) {
            $this->logger->warning('Unknown webhook event type, not sending', ['event' => $eventType]);
            return false;
        }

        $value = $this->getConfig($configKey, $salesChannelId);

        return $value === null ? true : (bool) $value;
    }

    /**
     * Asynchron über die Message Queue senden? Standard: ja.
     */
    private function isAsync(?string $salesChannelId): bool
    {
        $value = $this->getConfig('asyncDelivery', $salesChannelId);

        return $value === null ? true : (bool) $value;
    }

    /**
     * Nur https ist erlaubt; http ausschließlich für lokale Entwicklungs-Hosts.
     */
    public function isUrlAllowed(string $url): bool
    {
        $parts = parse_url(trim($url));

        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);

        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && \in_array($host, self::PLAIN_HTTP_HOSTS, true);
    }

    private function getTimeout(?string $salesChannelId): int
    {
        $value = (int) ($this->getConfig('timeout', $salesChannelId) ?? self::DEFAULT_TIMEOUT_SECONDS);

        return max(1, min(self::MAX_TIMEOUT_SECONDS, $value));
    }

    private function truncate(string $text): string
    {
        if (mb_strlen($text) <= self::MAX_LOGGED_RESPONSE_LENGTH) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_LOGGED_RESPONSE_LENGTH) . '…';
    }

    /**
     * Get a preset by name.
     */
    private function getPreset(string $name): PresetInterface
    {
        return $this->presets[$name] ?? $this->presets['custom'];
    }

    /**
     * Get a configuration value.
     */
    private function getConfig(string $key, ?string $salesChannelId): mixed
    {
        return $this->systemConfigService->get(self::CONFIG_PREFIX . $key, $salesChannelId);
    }

    /**
     * Get all available presets.
     *
     * @return array<string, PresetInterface>
     */
    public function getAvailablePresets(): array
    {
        return $this->presets;
    }
}
