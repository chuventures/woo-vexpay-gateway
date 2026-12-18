<?php
/**
 * Every case of the VEX Pay store-plugin contract (pinned tarball) through this plugin's copy of
 * the shared core, reported one PHPUnit case per contract case.
 *
 * @package VEXPay_Gateway
 */

declare(strict_types=1);

namespace VexPay\WooGateway\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VexPay\WooGateway\Core\Contract;

final class ContractTest extends TestCase
{
    /** @var array<string, ?string>|null */
    private static ?array $results = null;

    /** @return array<string, ?string> */
    private static function results(): array
    {
        return self::$results ??= ContractRunner::run(ContractRunner::load());
    }

    /** @return iterable<string, array{string}> */
    public static function cases(): iterable
    {
        foreach (array_keys(self::results()) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('cases')]
    public function testCase(string $name): void
    {
        self::assertNull(self::results()[$name], $name);
    }

    public function testRunsThisPluginsCopyOfTheCore(): void
    {
        $file = (string) (new \ReflectionClass(Contract::class))->getFileName();
        self::assertStringStartsWith(dirname(__DIR__, 2) . '/includes/core/', $file);
    }

    public function testIsPinnedToTheContractVersionItWasWrittenFor(): void
    {
        self::assertSame(ContractRunner::VERSION, trim((string) file_get_contents(ContractRunner::dir() . '/VERSION')));
        self::assertGreaterThan(80, count(self::results()));
    }

    /** @return iterable<string, array{callable}> */
    public static function edits(): iterable
    {
        yield 'rank' => [static function (array &$c): void { $c['rank']['cases'][2]['apply'] = !$c['rank']['cases'][2]['apply']; }];
        yield 'updates' => [static function (array &$c): void { $c['updates']['cases'][1]['steps'][1]['expect']['report'] = 'paid'; }];
        yield 'webhooks' => [static function (array &$c): void { $c['webhooks']['cases'][10]['expect']['http'] = 200; }];
        yield 'references' => [static function (array &$c): void { $c['references']['build'][8]['error'] = 'bad_prefix'; }];
        yield 'retries' => [static function (array &$c): void { $c['retries']['cases'][4]['expect']['alert'] = false; }];
        yield 'refunds' => [static function (array &$c): void { $c['refunds']['refund'][5]['expect'] = ['action' => 'reverse']; }];
    }

    #[DataProvider('edits')]
    public function testFailsWhenOneExpectedValueIsEdited(callable $edit): void
    {
        $c = ContractRunner::load();
        $edit($c);
        self::assertCount(1, array_filter(ContractRunner::run($c), static fn (?string $miss): bool => null !== $miss));
    }

    public function testWooReferencesFitTheContract(): void
    {
        // Woo's `wc_order_<id>` is prefix `wc_` + attempt id `order_<id>` (a prefix is one word and `_`).
        self::assertSame(['error' => 'bad_prefix'], Contract::buildReference('wc_order_', '42'));
        self::assertSame(['reference' => 'wc_order_42'], Contract::buildReference('wc_', 'order_42'));
        self::assertSame(['prefix' => 'wc_', 'attemptId' => 'order_42'], Contract::parseReference('wc_order_42', ['wc_']));
        self::assertNull(Contract::parseReference('lp_1_42', ['wc_']));
    }
}
