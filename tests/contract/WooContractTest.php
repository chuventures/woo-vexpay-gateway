<?php
/**
 * This plugin's own webhook path and order decisions against the store-plugin contract
 * (commerce-plugin-core 7.2): every contract webhook case through VEXPay_Contract::webhook(), the
 * order → stored-attempt mapping, and the cases that differed before 1.6.0.
 *
 * @package VEXPay_Gateway
 */

declare(strict_types=1);

namespace VexPay\WooGateway\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VEXPay_Contract;
use VexPay\WooGateway\Core\Contract;

final class WooContractTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function webhookCases(): iterable
    {
        foreach (ContractRunner::load()['webhooks']['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('webhookCases')]
    public function testWebhookCaseThroughThePluginsHandler(array $case): void
    {
        $w = ContractRunner::load()['webhooks'];
        $r = VEXPay_Contract::webhook(
            $case['body'],
            (string) ($case['header'] ?? ''),
            static fn (string $ref): ?array => $w['attempts'][$ref] ?? null,
            ['prefixes' => $w['prefixes'], 'now' => $w['now'], 'toleranceSeconds' => $w['toleranceSeconds']]
        );
        $got = ['http' => $r['http'], 'outcome' => $r['outcome'], 'body' => $r['body']];
        if (isset($r['decision'])) {
            $got['decision'] = $r['decision'];
        }
        self::assertSame(ContractRunner::canonical($case['expect']), ContractRunner::canonical($got));
    }

    /** A direct card payment carries its own externalRef, no hosted session. */
    public function testDirectPaymentsAreFoundByTheirExternalRef(): void
    {
        self::assertSame('wc_order_7', VEXPay_Contract::reference_of(['externalRef' => 'wc_order_7']));
        self::assertSame('wc_order_7', VEXPay_Contract::reference_of(['externalRef' => 'pl_x', 'checkoutSession' => ['reference' => 'wc_order_7']]));
        self::assertNull(VEXPay_Contract::reference_of(['paymentId' => 'p1']));

        $secret = 'whsec_test';
        $raw = json_encode(['event' => 'payment.completed', 'data' => ['externalRef' => 'wc_order_7', 'status' => 'COMPLETED']]);
        $now = 1_800_000_000;
        $header = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $raw, $secret);
        $lookup = static fn (string $ref): ?array => 'wc_order_7' === $ref
            ? ['secret' => $secret, 'stored' => ['vexpay_status' => 'PENDING', 'wc_status' => 'on-hold'], 'sessionClosed' => true]
            : null;

        $r = VEXPay_Contract::webhook($raw, $header, $lookup, ['now' => $now]);
        self::assertSame('applied', $r['outcome']);
        self::assertSame('paid', $r['decision']['report']);

        // The legacy `sha256=` header alone is refused (no timestamp, so it could be replayed).
        $legacy = 'sha256=' . hash_hmac('sha256', $raw, $secret);
        self::assertSame(401, VEXPay_Contract::webhook($raw, $legacy, $lookup, ['now' => $now])['http']);
        // Replayed after 5 minutes.
        self::assertSame(401, VEXPay_Contract::webhook($raw, $header, $lookup, ['now' => $now + 301])['http']);
        // Another store's order (or a payment link) with no signature: 200, not 401.
        self::assertSame(['http' => 200, 'outcome' => 'ignored', 'body' => ['received' => true]], VEXPay_Contract::webhook(json_encode(['data' => ['externalRef' => 'wc_order_8']]), '', $lookup, ['now' => $now]));
        self::assertSame(['http' => 200, 'outcome' => 'ignored', 'body' => ['received' => true]], VEXPay_Contract::webhook(json_encode(['data' => ['externalRef' => 'pl_abc']]), '', $lookup, ['now' => $now]));
        self::assertSame(400, VEXPay_Contract::webhook('{', '', $lookup)['http']);
    }

    public function testStoredAttemptFromAnOrder(): void
    {
        $none = ['status' => null, 'reported' => 'none', 'closed' => false, 'canceled' => false, 'followUp' => null];
        self::assertEquals($none, VEXPay_Contract::stored(['wc_status' => 'pending']));
        self::assertEquals(['status' => 'PENDING', 'reported' => 'pending'] + $none, VEXPay_Contract::stored(['vexpay_status' => 'AC00', 'wc_status' => 'on-hold']));
        self::assertEquals(['status' => 'COMPLETED', 'reported' => 'paid', 'closed' => true] + $none, VEXPay_Contract::stored(['vexpay_status' => 'ACCP', 'is_paid' => true, 'wc_status' => 'processing']));
        self::assertEquals(['status' => 'FAILED', 'reported' => 'failed', 'closed' => true] + $none, VEXPay_Contract::stored(['vexpay_status' => 'FAILED', 'wc_status' => 'failed', 'closed' => true]));
        // Failed by an earlier try (or before 1.6.0): a later payment can still complete it.
        self::assertEquals(['status' => 'FAILED'] + $none, VEXPay_Contract::stored(['vexpay_status' => 'FAILED', 'wc_status' => 'failed']));
        self::assertEquals(['status' => 'PENDING', 'canceled' => true] + $none, VEXPay_Contract::stored(['vexpay_status' => 'PARTIAL', 'wc_status' => 'cancelled']));
        self::assertEquals(['status' => 'CANCELED'] + $none, VEXPay_Contract::stored(['vexpay_status' => 'EXPIRED_REFUND', 'wc_status' => 'cancelled']));
        self::assertEquals(['status' => 'REVERSED', 'reported' => 'refunded', 'closed' => true] + $none, VEXPay_Contract::stored(['vexpay_status' => 'REVERSED', 'wc_status' => 'refunded']));
        self::assertEquals(['followUp' => 'underpaid', 'status' => 'UNDERPAID', 'closed' => true] + $none, VEXPay_Contract::stored(['vexpay_status' => 'UNDERPAID', 'wc_status' => 'on-hold', 'closed' => true, 'follow_up' => 'underpaid']));
        self::assertEquals($none, VEXPay_Contract::stored(['vexpay_status' => 'SOMETHING_NEW', 'wc_status' => 'pending']));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, string, ?bool, string}> */
    public static function scenarios(): iterable
    {
        $fresh = ['vexpay_status' => 'PENDING', 'wc_status' => 'on-hold'];
        $paid = ['vexpay_status' => 'COMPLETED', 'is_paid' => true, 'wc_status' => 'processing', 'closed' => true];
        yield 'card paid' => [$fresh, ['status' => 'COMPLETED'], '', true, 'complete'];
        yield 'card failed is final (owner 2026-12-17)' => [$fresh, ['status' => 'FAILED'], '', true, 'fail'];
        yield 'status from the event name' => [$fresh, [], 'payment.completed', true, 'complete'];
        yield 'bank code ACCP' => [$fresh, ['status' => 'ACCP'], '', true, 'complete'];
        yield 'late pending after paid' => [$paid, ['status' => 'PENDING'], '', true, 'ignore'];
        yield 'late failed after paid' => [$paid, ['status' => 'FAILED'], '', true, 'ignore'];
        yield 'duplicate paid' => [$paid, ['status' => 'COMPLETED'], '', true, 'none'];
        yield 'USDT failed try, session still open' => [$fresh, ['status' => 'FAILED'], '', null, 'none'];
        yield 'USDT canceled because expired, session not known' => [$fresh, ['status' => 'CANCELED', 'cancelReason' => 'expired'], '', null, 'none'];
        yield 'USDT session expired' => [$fresh, ['status' => 'EXPIRED'], '', true, 'fail'];
        yield 'underpaid is held, not paid' => [$fresh, ['status' => 'COMPLETED', 'underpaid' => true], '', true, 'underpaid'];
        yield 'underpaid by failure code' => [$fresh, ['status' => 'COMPLETED', 'failureCode' => 'UNDERPAID'], '', null, 'underpaid'];
        yield 'paid after the store cancelled' => [['vexpay_status' => 'PENDING', 'wc_status' => 'cancelled'], ['status' => 'COMPLETED'], '', true, 'paid_after_cancel'];
        yield 'reversed after paid' => [$paid, ['status' => 'REVERSED'], '', true, 'refund'];
        yield 'reversed before it was paid' => [$fresh, ['status' => 'REVERSED'], '', true, 'none'];
        yield 'retry after an earlier failure pays' => [['vexpay_status' => 'FAILED', 'wc_status' => 'failed'], ['status' => 'COMPLETED'], '', true, 'complete'];
        yield 'unknown status changes nothing' => [$fresh, ['status' => 'WHATEVER'], '', true, 'ignore'];
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<string, mixed> $data
     */
    #[DataProvider('scenarios')]
    public function testOrderAction(array $facts, array $data, string $event, ?bool $sessionClosed, string $action): void
    {
        self::assertSame($action, VEXPay_Contract::action(VEXPay_Contract::decide($facts, $data, $event, $sessionClosed)));
    }

    public function testReferencesFitTheContract(): void
    {
        self::assertNotNull(Contract::parseReference('wc_order_42', VEXPay_Contract::PREFIXES));
    }
}
