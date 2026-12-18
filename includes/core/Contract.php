<?php

// Copied from packages/vexpay/plugin-php-core 1.2.0 by packages/vexpay/commerce-core/scripts/copy-core.mjs. Do not edit here: change the core and copy again.

declare(strict_types=1);

namespace VexPay\WooGateway\Core;

/**
 * The VEX Pay store-plugin contract (packages/vexpay/commerce-core/contract), in PHP.
 * Pure functions over plain arrays shaped like the contract's JSON, so a plugin stores
 * and passes them as it likes. Every function passes the same fixtures as the TypeScript core.
 *
 * Stored attempt: ['status' => ?string, 'reported' => string, 'closed' => bool, 'canceled' => bool, 'followUp' => ?string]
 * Observation:    ['status' => string, 'underpaid' => ?bool, 'sessionClosed' => ?bool, 'cancelReason' => ?string]
 * Decision:       ['apply' => bool, 'status' => ?string, 'close' => bool, 'followUp' => ?string, 'report' => ?string]
 */
final class Contract
{
    /** A stored VEX Pay status only moves to the same or a later stage. */
    public const STATUS_RANK = ['PENDING' => 0, 'FAILED' => 1, 'CANCELED' => 1, 'UNDERPAID' => 2, 'COMPLETED' => 2, 'REVERSED' => 3];

    private const REPORT_RANK = ['none' => 0, 'pending' => 1, 'paid' => 2, 'failed' => 2, 'refund_pending' => 2, 'refunded' => 3];

    public const MAX_REFERENCE_LENGTH = 64;

    public const MAX_SYNC_FAILURES = 8;

    private const FIRST_RETRY_MS = 300000;

    private const MAX_RETRY_MS = 21600000;

    /** Methods VEX Pay can refund through its API, always in full. */
    public const REFUNDABLE_METHODS = ['C2P', 'COP'];

    public static function shouldApplyStatus(?string $current, string $next): bool
    {
        if ($current === null || $current === '' || !isset(self::STATUS_RANK[$current]) || !isset(self::STATUS_RANK[$next])) {
            return true;
        }

        return self::STATUS_RANK[$next] >= self::STATUS_RANK[$current];
    }

    /**
     * Stored attempt + one VEX Pay observation → what changes.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $obs
     *
     * @return array{apply: bool, status: ?string, close: bool, followUp: ?string, report: ?string}
     */
    public static function decideUpdate(array $stored, array $obs): array
    {
        $in = (string) $obs['status'];
        $underpaid = ($obs['underpaid'] ?? null) === true;
        $sessionClosed = ($obs['sessionClosed'] ?? null) === true;
        $status = $in === 'EXPIRED' ? 'CANCELED' : ($in === 'COMPLETED' && $underpaid ? 'UNDERPAID' : $in);

        if (!self::shouldApplyStatus($stored['status'] ?? null, $status)) {
            return ['apply' => false, 'status' => $stored['status'] ?? null, 'close' => false, 'followUp' => null, 'report' => null];
        }

        $closesNow = $in === 'COMPLETED'
            || $in === 'EXPIRED'
            || (($in === 'FAILED' || $in === 'CANCELED') && $sessionClosed);

        $canceled = ($stored['canceled'] ?? false) === true;
        $target = match ($in) {
            'PENDING' => $canceled ? null : 'pending',
            'COMPLETED' => $underpaid || $canceled ? null : 'paid',
            'FAILED' => $sessionClosed ? 'failed' : null,
            // Contract 1.1.0: canceled (also as expired) is final only once the session is closed.
            'CANCELED' => $sessionClosed ? 'failed' : null,
            'EXPIRED' => 'failed',
            'REVERSED' => 'refunded',
            default => null,
        };

        $followUp = null;
        if ($in === 'COMPLETED') {
            $followUp = $underpaid ? 'underpaid' : ($canceled ? 'paid_after_cancel' : null);
        }

        return [
            'apply' => true,
            'status' => $status,
            'close' => $closesNow && ($stored['closed'] ?? false) !== true,
            'followUp' => $followUp,
            'report' => $target !== null && self::canReport((string) ($stored['reported'] ?? 'none'), $target) ? $target : null,
        ];
    }

    /**
     * The stored attempt after a decision; $reportOk is false when the platform refused the report.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $d
     *
     * @return array{status: ?string, reported: string, closed: bool, canceled: bool, followUp: ?string}
     */
    public static function nextState(array $stored, array $d, bool $reportOk = true): array
    {
        return [
            'status' => $d['apply'] ? $d['status'] : ($stored['status'] ?? null),
            'reported' => $d['report'] !== null && $reportOk ? $d['report'] : (string) ($stored['reported'] ?? 'none'),
            'closed' => ($stored['closed'] ?? false) === true || $d['close'] === true,
            'canceled' => ($stored['canceled'] ?? false) === true,
            'followUp' => $d['followUp'] ?? ($stored['followUp'] ?? null),
        ];
    }

    private static function canReport(string $current, string $target): bool
    {
        if ($target === 'refunded') {
            return $current === 'paid' || $current === 'refund_pending';
        }
        if (in_array($current, ['paid', 'failed', 'refunded', 'refund_pending'], true)) {
            return false;
        }

        return self::REPORT_RANK[$target] > (self::REPORT_RANK[$current] ?? 0);
    }

    /**
     * reference = prefix + attempt id, at most 64 characters, never truncated.
     *
     * @return array{reference: string}|array{error: string}
     */
    public static function buildReference(string $prefix, string $attemptId): array
    {
        if (preg_match('/^[a-z][a-z0-9]{0,7}_$/', $prefix) !== 1) {
            return ['error' => 'bad_prefix'];
        }
        if ($attemptId === '' || preg_match('/^[A-Za-z0-9._:-]+$/', $attemptId) !== 1) {
            return ['error' => 'bad_attempt_id'];
        }
        $reference = $prefix . $attemptId;
        if (strlen($reference) > self::MAX_REFERENCE_LENGTH) {
            return ['error' => 'too_long'];
        }

        return ['reference' => $reference];
    }

    /**
     * The known prefix (longest match) and attempt id of a reference, or null when it isn't ours.
     *
     * @param list<string> $prefixes
     *
     * @return array{prefix: string, attemptId: string}|null
     */
    public static function parseReference(?string $reference, array $prefixes): ?array
    {
        if ($reference === null || $reference === '') {
            return null;
        }
        usort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($prefixes as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                $attemptId = substr($reference, strlen($prefix));

                return $attemptId !== '' && preg_match('/^[A-Za-z0-9._:-]+$/', $attemptId) === 1
                    ? ['prefix' => $prefix, 'attemptId' => $attemptId]
                    : null;
            }
        }

        return null;
    }

    /** Wait before the next try after $failures failed reports: 5, 10, 20 … minutes, capped at 6 hours. */
    public static function syncBackoffMs(int $failures): int
    {
        $exp = max($failures - 1, 0);
        if ($exp >= 31) {
            return self::MAX_RETRY_MS;
        }

        return min(self::FIRST_RETRY_MS * (2 ** $exp), self::MAX_RETRY_MS);
    }

    /**
     * After a failed report: try again later, or stop and alert ops once.
     *
     * @return array{retryInMs: ?int, alert: bool}
     */
    public static function decideRetry(int $failures, bool $alreadyAlerted): array
    {
        if ($failures < self::MAX_SYNC_FAILURES) {
            return ['retryInMs' => self::syncBackoffMs($failures), 'alert' => false];
        }

        return ['retryInMs' => null, 'alert' => !$alreadyAlerted];
    }

    /**
     * A platform asks for a refund. Anything VEX Pay can't do by itself is marked for follow-up,
     * reported to the platform as pending and alerted to ops once; never dropped.
     *
     * @param array{reported: string, method: ?string, amount: int|float|null, total: int|float} $r
     *
     * @return array<string, mixed>
     */
    public static function decideRefund(array $r): array
    {
        if ($r['reported'] === 'refund_pending') {
            return ['action' => 'already_in_process'];
        }
        if ($r['reported'] !== 'paid') {
            return ['action' => 'reject', 'reason' => 'not_paid'];
        }
        $full = $r['amount'] === null || abs((float) $r['amount'] - (float) $r['total']) < 0.01;
        if (!$full) {
            return ['action' => 'follow_up', 'reason' => 'partial_refund', 'report' => 'refund_pending', 'alert' => true];
        }
        if ($r['method'] === null || !in_array($r['method'], self::REFUNDABLE_METHODS, true)) {
            return ['action' => 'follow_up', 'reason' => 'manual_refund', 'report' => 'refund_pending', 'alert' => true];
        }

        return ['action' => 'reverse'];
    }

    /** @return array{report: string} */
    public static function afterReversal(bool $confirmed): array
    {
        return ['report' => $confirmed ? 'refunded' : 'refund_pending'];
    }

    /**
     * The platform cancels an attempt. Unknown or already canceled: success, no effect.
     *
     * @param array{canceled: bool}|null $stored
     *
     * @return array{effect: string}
     */
    public static function decideCancel(?array $stored): array
    {
        return ['effect' => $stored !== null && ($stored['canceled'] ?? false) !== true ? 'cancel' : 'none'];
    }
}
