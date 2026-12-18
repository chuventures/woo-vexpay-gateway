<?php

// Copied from packages/vexpay/plugin-php-core 1.2.0 by packages/vexpay/commerce-core/scripts/copy-core.mjs. Do not edit here: change the core and copy again.

declare(strict_types=1);

namespace VexPay\WooGateway\Core;

/**
 * An error answer from the VEX Pay API, mapped exactly as the official SDKs map it
 * (packages/vexpay/sdk-spec/fixtures/error-mapping.json).
 */
final class ApiError extends \RuntimeException
{
    /** Legacy `error` values that are codes, not HTTP reason phrases. */
    private const MACHINE_CODE = '/^[a-z][a-z0-9_]*$/';

    /** `code`: lowercase snake_case, or an uppercase risk or bank code. */
    private const API_CODE = '/^[A-Za-z0-9][A-Za-z0-9_]*$/';

    /**
     * @param string $errorClass invalid_request | authentication | not_found | conflict | rate_limit | api | connection
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly string $errorClass,
        public readonly ?string $errorCode,
        public readonly ?string $docUrl,
        public readonly ?string $requestId,
    ) {
        parent::__construct($message, $status);
    }

    public static function fromResponse(int $status, mixed $body, ?string $requestId): self
    {
        $class = match (true) {
            $status === 429 => 'rate_limit',
            $status === 401 => 'authentication',
            $status === 404 => 'not_found',
            $status === 409 => 'conflict',
            $status >= 500 => 'api',
            default => 'invalid_request',
        };
        $docUrl = is_array($body) && is_string($body['docUrl'] ?? null) && $body['docUrl'] !== '' ? $body['docUrl'] : null;

        return new self(self::message($body, $status), $status, $class, self::code($body), $docUrl, $requestId);
    }

    /** The network failed or timed out; nothing is known about the outcome. */
    public static function connection(string $message): self
    {
        return new self($message, 0, 'connection', null, null, null);
    }

    private static function code(mixed $body): ?string
    {
        if (!is_array($body)) {
            return null;
        }
        $code = $body['code'] ?? null;
        if (is_string($code) && preg_match(self::API_CODE, $code) === 1) {
            return $code;
        }
        $error = $body['error'] ?? null;

        return is_string($error) && preg_match(self::MACHINE_CODE, $error) === 1 ? $error : null;
    }

    private static function message(mixed $body, int $status): string
    {
        if (is_array($body)) {
            $message = $body['message'] ?? null;
            if (is_array($message)) {
                return implode('; ', array_map(static fn ($part): string => (string) $part, $message));
            }
            if (is_string($message) && $message !== '') {
                return $message;
            }
            $error = $body['error'] ?? null;
            if (is_string($error) && $error !== '') {
                return $error;
            }
        }
        if (is_string($body) && $body !== '') {
            return $body;
        }

        return sprintf('VEX Pay API responded with HTTP %d', $status);
    }
}
