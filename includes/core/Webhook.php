<?php

// Copied from packages/vexpay/plugin-php-core 1.2.0 by packages/vexpay/commerce-core/scripts/copy-core.mjs. Do not edit here: change the core and copy again.

declare(strict_types=1);

namespace VexPay\WooGateway\Core;

/**
 * Inbound VEX Pay webhooks for a store plugin: the signature check and the order every plugin
 * follows (parse → our reference? → known attempt? → signature → decide).
 */
final class Webhook
{
    public const SIGNATURE_HEADER = 'VexPay-Signature';

    public const DEFAULT_TOLERANCE_SECONDS = 300;

    /** `t=<unix>,v1=<hex hmac_sha256(secret, "<t>.<raw body>")>`, as every VEX Pay SDK checks it. */
    public static function verifySignature(string $rawBody, ?string $header, ?string $secret, int $now, int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS): bool
    {
        if ($header === null || $header === '' || $secret === null || $secret === '') {
            return false;
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2) {
                continue;
            }
            [$key, $value] = [trim($pair[0]), trim($pair[1])];
            if ($key === 't' && preg_match('/^\d+$/', $value) === 1) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || $signatures === []) {
            return false;
        }
        if ($toleranceSeconds > 0 && abs($now - $timestamp) > $toleranceSeconds) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        $ok = false;
        foreach ($signatures as $candidate) {
            // Check every candidate, no early exit.
            $ok = hash_equals($expected, $candidate) || $ok;
        }

        return $ok;
    }

    /**
     * Decides what to do with one delivery. $lookup gets a reference and returns what the plugin
     * knows about that attempt, or null when it has none:
     * ['secret' => ?string, 'stored' => array (stored attempt), 'sessionClosed' => ?bool].
     * A payment that isn't ours and an unknown attempt get the same 200, so VEX Pay doesn't retry
     * and the endpoint reveals nothing.
     *
     * @param callable(string): (array<string, mixed>|null) $lookup
     * @param array{prefixes: list<string>, now: int, toleranceSeconds?: int} $options
     *
     * @return array<string, mixed> ['http', 'outcome', 'body'] plus 'reference', 'observation', 'decision' when applied
     */
    public static function decide(string $rawBody, ?string $header, callable $lookup, array $options): array
    {
        try {
            $parsed = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['http' => 400, 'outcome' => 'invalid_json', 'body' => ['error' => 'Invalid JSON']];
        }
        $data = is_array($parsed) && is_array($parsed['data'] ?? null) ? $parsed['data'] : [];
        $session = is_array($data['checkoutSession'] ?? null) ? $data['checkoutSession'] : [];
        $reference = is_string($session['reference'] ?? null) ? $session['reference'] : null;

        if (Contract::parseReference($reference, $options['prefixes']) === null) {
            return self::ignored();
        }
        $attempt = $lookup($reference);
        if ($attempt === null) {
            return self::ignored();
        }
        $tolerance = $options['toleranceSeconds'] ?? self::DEFAULT_TOLERANCE_SECONDS;
        if (!self::verifySignature($rawBody, $header, $attempt['secret'] ?? null, $options['now'], $tolerance)) {
            return ['http' => 401, 'outcome' => 'bad_signature', 'body' => ['error' => 'Invalid signature']];
        }

        $observation = ['status' => (string) ($data['status'] ?? '')];
        if (($data['underpaid'] ?? null) === true) {
            $observation['underpaid'] = true;
        }
        if (is_string($data['cancelReason'] ?? null)) {
            $observation['cancelReason'] = $data['cancelReason'];
        }
        if (array_key_exists('sessionClosed', $attempt) && is_bool($attempt['sessionClosed'])) {
            $observation['sessionClosed'] = $attempt['sessionClosed'];
        }

        return [
            'http' => 200,
            'outcome' => 'applied',
            'body' => ['received' => true],
            'reference' => $reference,
            'observation' => $observation,
            'decision' => Contract::decideUpdate($attempt['stored'], $observation),
        ];
    }

    /** @return array{http: int, outcome: string, body: array{received: bool}} */
    private static function ignored(): array
    {
        return ['http' => 200, 'outcome' => 'ignored', 'body' => ['received' => true]];
    }
}
