<?php

// Copied from packages/vexpay/plugin-php-core 1.2.0 by packages/vexpay/commerce-core/scripts/copy-core.mjs. Do not edit here: change the core and copy again.

declare(strict_types=1);

namespace VexPay\WooGateway\Core;

/**
 * The few VEX Pay API calls a store plugin needs, with no dependencies, so the plugin never ships a
 * second copy of an HTTP library that the platform or another module already loads. Requests go
 * through the transport the plugin passes (WordPress plugins pass one over wp_remote_request() and
 * copy the core without CurlTransport.php), or CurlTransport when none is passed.
 * No automatic retries: the plugin's sweep re-reads instead, and POSTs carry an Idempotency-Key.
 */
final class Client
{
    public const DEFAULT_BASE_URL = 'https://api.vexpay.app';

    private const NAME = '/^[a-z0-9][a-z0-9._-]{0,39}$/';

    private const VERSION = '/^[0-9A-Za-z.+-]{1,32}$/';

    private readonly string $clientHeader;

    private readonly string $userAgent;

    /** @var callable(string, string, array<string, string>, ?string): array{status: int, headers: array<string, string>, body: string} */
    private $transport;

    /**
     * @param string $plugin the plugin's name in the VexPay-Client header, e.g. vexpay-prestashop
     * @param string $pluginVersion the plugin's version
     * @param array{name: string, version?: string} $platform the store platform and its version, e.g. ['name' => 'prestashop', 'version' => '9.0.1']
     * @param (callable(string, string, array<string, string>, ?string): array{status: int, headers: array<string, string>, body: string})|null $transport the platform's HTTP client, or null for CurlTransport
     */
    public function __construct(
        private readonly string $apiKey,
        string $plugin,
        string $pluginVersion,
        array $platform,
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
        ?callable $transport = null,
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('A VEX Pay API key is required.');
        }
        if (preg_match(self::NAME, $plugin) !== 1 || preg_match(self::VERSION, $pluginVersion) !== 1) {
            throw new \InvalidArgumentException('Invalid plugin name or version for the VexPay-Client header.');
        }
        self::assertAppInfo($platform);
        $payload = ['sdk' => $plugin, 'sdkVersion' => $pluginVersion];
        if (preg_match(self::VERSION, PHP_VERSION) === 1) {
            $payload['runtime'] = 'php';
            $payload['runtimeVersion'] = PHP_VERSION;
        }
        $payload['app'] = $platform;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- platform-neutral core; JSON_THROW_ON_ERROR covers what wp_json_encode() adds.
        $this->clientHeader = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->userAgent = $plugin . '/' . $pluginVersion . ' ' . $platform['name'] . (isset($platform['version']) ? '/' . $platform['version'] : '');
        if ($transport === null) {
            if (!class_exists(CurlTransport::class)) {
                throw new \LogicException('This copy of the VEX Pay core has no CurlTransport: pass a transport to Client.');
            }
            $transport = new CurlTransport();
        }
        $this->transport = $transport;
    }

    /** @param array<string, mixed> $app */
    public static function assertAppInfo(array $app): void
    {
        $name = $app['name'] ?? null;
        $version = $app['version'] ?? null;
        if (!is_string($name) || preg_match(self::NAME, $name) !== 1 || ($version !== null && (!is_string($version) || preg_match(self::VERSION, $version) !== 1))) {
            throw new \InvalidArgumentException('Invalid platform name or version for the VexPay-Client header.');
        }
    }

    public function clientHeader(): string
    {
        return $this->clientHeader;
    }

    /**
     * @param array<string, mixed> $params amount, currency, reference, successUrl, cancelUrl, …
     *
     * @return array<string, mixed>
     */
    public function createCheckoutSession(array $params, string $idempotencyKey): array
    {
        return $this->request('POST', '/v1/checkout/sessions', $params, $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function getCheckoutSession(string $id): array
    {
        return $this->request('GET', '/v1/checkout/sessions/' . rawurlencode($id));
    }

    /** @return array<string, mixed> */
    public function getPayment(string $id): array
    {
        return $this->request('GET', '/v1/payments/' . rawurlencode($id));
    }

    /** @return array<string, mixed> */
    public function reversePayment(string $id, string $idempotencyKey): array
    {
        return $this->request('POST', '/v1/payments/' . rawurlencode($id) . '/reverse', [], $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function refundCopPayment(string $id, string $idempotencyKey): array
    {
        return $this->request('POST', '/v1/cop/payments/' . rawurlencode($id) . '/refund', [], $idempotencyKey);
    }

    /**
     * @param array<string, mixed> $params url, events, description
     *
     * @return array<string, mixed> includes the signing secret once, on create
     */
    public function createWebhookEndpoint(array $params, string $idempotencyKey): array
    {
        return $this->request('POST', '/v1/webhooks', $params, $idempotencyKey);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public function updateWebhookEndpoint(string $id, array $params): array
    {
        return $this->request('PATCH', '/v1/webhooks/' . rawurlencode($id), $params);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $headers = [
            'x-api-key' => $this->apiKey,
            'VexPay-Client' => $this->clientHeader,
            'User-Agent' => $this->userAgent,
            'Accept' => 'application/json',
        ];
        $payload = null;
        if ($method !== 'GET') {
            $headers['Content-Type'] = 'application/json';
            // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- platform-neutral core; JSON_THROW_ON_ERROR covers what wp_json_encode() adds.
            $payload = json_encode($body === [] || $body === null ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $response = ($this->transport)($method, rtrim($this->baseUrl, '/') . $path, $headers, $payload);
        $status = $response['status'];
        $decoded = json_decode($response['body'], true);
        $parsed = json_last_error() === JSON_ERROR_NONE ? $decoded : $response['body'];
        if ($status >= 200 && $status < 300) {
            return is_array($parsed) ? $parsed : [];
        }
        $lower = array_change_key_case($response['headers']);

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- never printed: the plugin catches ApiError and shows its own escaped text.
        throw ApiError::fromResponse($status, $parsed, $lower['x-request-id'] ?? null);
    }
}
