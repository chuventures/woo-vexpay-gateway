<?php
/**
 * The VEX Pay store-plugin contract, read from the pinned tarball, run through this plugin's copy
 * of the shared PHP core (includes/core). Same checks as packages/vexpay/plugin-php-core.
 *
 * @package VEXPay_Gateway
 */

declare(strict_types=1);

namespace VexPay\WooGateway\Tests;

use VexPay\WooGateway\Core\Contract;
use VexPay\WooGateway\Core\Webhook;

final class ContractRunner
{
    /** The contract version this plugin follows (commerce-contract-<version>.tgz next to this file). */
    public const VERSION = '1.1.0';

    /** @return string The folder the pinned tarball is unpacked into. */
    public static function dir(): string
    {
        $tgz = __DIR__ . '/commerce-contract-' . self::VERSION . '.tgz';
        $dir = sys_get_temp_dir() . '/vexpay-woo-contract-' . self::VERSION . '-' . substr(hash_file('sha256', $tgz), 0, 12);
        if (!is_file($dir . '/VERSION')) {
            (new \PharData($tgz))->extractTo($dir, null, true);
        }

        return $dir;
    }

    /** @return array<string, mixed> */
    public static function load(): array
    {
        $out = [];
        foreach (['rank', 'updates', 'webhooks', 'references', 'retries', 'refunds'] as $name) {
            $out[$name] = json_decode((string) file_get_contents(self::dir() . "/{$name}.json"), true, 512, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $c
     *
     * @return array<string, ?string> case name → null when it passes, else what differs
     */
    public static function run(array $c): array
    {
        $results = [];
        $same = static function (string $where, mixed $got, mixed $want) use (&$results): void {
            // One result per case name; a multi-step case keeps its first mismatch.
            $miss = self::canonical($got) !== self::canonical($want)
                ? sprintf('got %s, want %s', self::canonical($got), self::canonical($want))
                : null;
            $name = preg_replace('/ step \d+$/', '', $where);
            if (!array_key_exists($name, $results) || null === $results[$name]) {
                $results[$name] = $miss;
            }
        };

        foreach ($c['rank']['cases'] as $k) {
            $same("rank {$k['current']}→{$k['next']}", Contract::shouldApplyStatus($k['current'], $k['next']), $k['apply']);
        }

        foreach ($c['updates']['cases'] as $k) {
            $stored = $k['start'];
            foreach ($k['steps'] as $i => $s) {
                $d = Contract::decideUpdate($stored, $s['observation']);
                $same(sprintf('updates "%s" step %d', $k['name'], $i + 1), $d, $s['expect']);
                $stored = Contract::nextState($stored, $d, $s['reportOk'] ?? true);
            }
        }

        $w = $c['webhooks'];
        $lookup = static fn (string $ref): ?array => $w['attempts'][$ref] ?? null;
        foreach ($w['cases'] as $k) {
            $r = Webhook::decide($k['body'], $k['header'], $lookup, ['prefixes' => $w['prefixes'], 'now' => $w['now'], 'toleranceSeconds' => $w['toleranceSeconds']]);
            $got = ['http' => $r['http'], 'outcome' => $r['outcome'], 'body' => $r['body']];
            if (isset($r['decision'])) {
                $got['decision'] = $r['decision'];
            }
            $same(sprintf('webhooks "%s"', $k['name']), $got, $k['expect']);
        }

        foreach ($c['references']['build'] as $k) {
            $want = isset($k['error']) ? ['error' => $k['error']] : ['reference' => $k['reference']];
            $same("references build {$k['prefix']}+{$k['attemptId']}", Contract::buildReference($k['prefix'], $k['attemptId']), $want);
        }
        foreach ($c['references']['parse'] as $k) {
            $same('references parse ' . ($k['reference'] ?? 'null'), Contract::parseReference($k['reference'], $k['prefixes']), $k['expect']);
        }

        foreach ($c['retries']['cases'] as $k) {
            $same("retries {$k['failures']}", Contract::decideRetry($k['failures'], $k['alreadyAlerted']), $k['expect']);
        }
        foreach ($c['retries']['backoff'] as $k) {
            $same("backoff {$k['failures']}", Contract::syncBackoffMs($k['failures']), $k['ms']);
        }

        foreach ($c['refunds']['refund'] as $k) {
            $same(sprintf('refund "%s"', $k['name']), Contract::decideRefund($k['request']), $k['expect']);
        }
        foreach ($c['refunds']['afterReversal'] as $k) {
            $same('afterReversal', Contract::afterReversal($k['confirmed']), $k['expect']);
        }
        foreach ($c['refunds']['cancel'] as $k) {
            $same(sprintf('cancel "%s"', $k['name']), Contract::decideCancel($k['stored']), $k['expect']);
        }

        return $results;
    }

    /** Strict comparison that ignores key order: JSON with keys sorted (1 ≠ true ≠ "1", null ≠ missing). */
    public static function canonical(mixed $v): string
    {
        return json_encode(self::sortKeys($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        if (array_is_list($v)) {
            return array_map(self::sortKeys(...), $v);
        }
        ksort($v);

        return array_map(self::sortKeys(...), $v);
    }
}
