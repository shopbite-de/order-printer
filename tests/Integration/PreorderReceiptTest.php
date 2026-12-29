<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Veliu\OrderPrinter\Infra\EscPos\PrintProcessor;
use Veliu\OrderPrinter\Infra\Shopware\OrderRepository;
use Veliu\OrderPrinter\Tests\Support\FakeShopware;

/**
 * The black block on the receipt of an order for another day (custom field shopbite_wished_at), and
 * "NICHT HEUTE" on it while the day of shopbite_print_at has not come.
 */
final class PreorderReceiptTest extends TestCase
{
    private string $projectDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/order-printer-'.bin2hex(random_bytes(6));
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    /** Printed at the wished moment. The bytes are written out: every line has 21 characters at double width. */
    #[DataProvider('otherDays')]
    public function testAnotherDayStandsOnTheReceipt(string $orderedAt, string $wishedAt, string $expected): void
    {
        $receipt = $this->receipt($orderedAt, ['shopbite_wished_at' => $wishedAt], $wishedAt);

        self::assertStringContainsString(
            "\x1D!\x11Lieferung\n\n\x1DB\x01    VORBESTELLUNG    \n   ".$expected."   \x1DB\x00\n",
            $receipt,
            'double width and height, reverse colours',
        );
        self::assertSame(1, substr_count($receipt, 'VORBESTELLUNG'));
        self::assertStringNotContainsString('NICHT HEUTE', $receipt);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function otherDays(): iterable
    {
        yield 'next day' => ['2027-01-01T18:00:00+00:00', '2027-01-02T18:30:00+01:00', 'Sa 02.01. 18:30'];
        yield 'UTC, as Shopware returns a date field' => ['2027-01-01T18:00:00+00:00', '2027-01-02T17:30:00.000+00:00', 'Sa 02.01. 18:30'];
        yield 'ordered minutes before midnight' => ['2027-01-01T22:50:00+00:00', '2027-01-02T00:10:00+01:00', 'Sa 02.01. 00:10'];
        yield 'same UTC day, next day in the shop' => ['2027-01-01T12:00:00+00:00', '2027-01-01T23:30:00+00:00', 'Sa 02.01. 00:30'];
        yield 'ordered in winter time for summer time' => ['2027-03-27T12:00:00+00:00', '2027-03-28T16:30:00+00:00', 'So 28.03. 18:30'];
        yield 'ordered in summer time for winter time' => ['2027-10-30T12:00:00+00:00', '2027-10-31T17:30:00+00:00', 'So 31.10. 18:30'];
        yield 'every weekday: Monday' => ['2027-01-01T12:00:00+00:00', '2027-01-04T18:30:00+01:00', 'Mo 04.01. 18:30'];
        yield 'every weekday: Tuesday' => ['2027-01-01T12:00:00+00:00', '2027-01-05T18:30:00+01:00', 'Di 05.01. 18:30'];
        yield 'every weekday: Wednesday' => ['2027-01-01T12:00:00+00:00', '2027-01-06T18:30:00+01:00', 'Mi 06.01. 18:30'];
        yield 'every weekday: Thursday' => ['2027-01-01T12:00:00+00:00', '2027-01-07T18:30:00+01:00', 'Do 07.01. 18:30'];
        yield 'every weekday: Friday' => ['2027-01-01T12:00:00+00:00', '2027-01-08T18:30:00+01:00', 'Fr 08.01. 18:30'];
    }

    /** @param array<string, mixed> $printAt */
    #[DataProvider('daysOfPrinting')]
    public function testNotTodayStandsOnTheReceiptUntilItsDayHasCome(array $printAt, string $wishedAt, string $printedAt, bool $isEarly): void
    {
        $receipt = $this->receipt('2026-12-20T12:00:00+00:00', ['shopbite_wished_at' => $wishedAt] + $printAt, $printedAt);

        $day = "    VORBESTELLUNG    \n";
        self::assertSame($isEarly ? 1 : 0, substr_count($receipt, "\x1DB\x01     NICHT HEUTE     \n".$day));
        self::assertSame($isEarly ? 0 : 1, substr_count($receipt, "\x1DB\x01".$day));
        self::assertSame($isEarly ? 1 : 0, substr_count($receipt, 'NICHT HEUTE'));
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, bool}> */
    public static function daysOfPrinting(): iterable
    {
        $at = static fn (mixed $printAt): array => ['shopbite_print_at' => $printAt];

        // Saturday, 2 January 2027
        $day = [$at('2027-01-02T06:00:00+01:00'), '2027-01-02T18:30:00+01:00'];
        yield 'a week before' => [...$day, '2026-12-26T18:30:00+01:00', true];
        yield 'the day before' => [...$day, '2027-01-01T20:00:00+01:00', true];
        yield 'the last second of the day before' => [...$day, '2027-01-01T23:59:59+01:00', true];
        yield 'midnight' => [...$day, '2027-01-02T00:00:00+01:00', false];
        yield 'on the day, before the receipt is due' => [...$day, '2027-01-02T05:59:59+01:00', false];
        yield 'on the day, when it is due' => [...$day, '2027-01-02T06:00:00+01:00', false];
        yield 'on the day, in the evening' => [...$day, '2027-01-02T23:59:59+01:00', false];
        yield 'the day after' => [...$day, '2027-01-03T00:00:00+01:00', false];
        yield 'next year, earlier in the calendar' => [$at('2026-12-31T06:00:00+01:00'), '2026-12-31T18:30:00+01:00', '2027-01-01T12:00:00+01:00', false];
        yield 'the clock of the printer runs in UTC, midnight has passed in the shop' => [...$day, '2027-01-01T23:00:00+00:00', false];
        yield 'the clock of the printer runs in UTC, midnight is to come in the shop' => [...$day, '2027-01-01T22:59:59+00:00', true];
        yield 'print time in UTC, as Shopware returns a date field' => [$at('2027-01-01T23:30:00.000+00:00'), '2027-01-02T08:00:00+01:00', '2027-01-02T00:00:00+01:00', false];

        // open on Friday from 18:00 to 02:00, wished for Saturday 00:30
        $night = [$at('2027-01-01T06:00:00+01:00'), '2027-01-02T00:30:00+01:00'];
        yield 'service past midnight, the day before it opens' => [...$night, '2026-12-31T23:59:59+01:00', true];
        yield 'service past midnight, on its first day' => [...$night, '2027-01-01T00:00:00+01:00', false];
        yield 'service past midnight, after midnight' => [...$night, '2027-01-02T00:10:00+01:00', false];

        // opens on Saturday at 00:00, the kitchen has to start on Friday: known limit, Friday counts as its day
        yield 'kitchen starts the evening before, printed by hand that morning' => [$at('2027-01-01T23:00:00+01:00'), '2027-01-02T00:30:00+01:00', '2027-01-01T09:00:00+01:00', false];

        // 28 March 2027 has 23 hours, 31 October 2027 has 25
        $spring = [$at('2027-03-28T06:00:00+02:00'), '2027-03-28T18:30:00+02:00'];
        yield 'summer time begins, the last second before the day' => [...$spring, '2027-03-27T22:59:59+00:00', true];
        yield 'summer time begins, the first second of the day' => [...$spring, '2027-03-27T23:00:00+00:00', false];
        yield 'day after summer time began, last second before it' => [$at('2027-03-29T06:00:00+02:00'), '2027-03-29T18:30:00+02:00', '2027-03-28T21:59:59+00:00', true];
        yield 'day after summer time began, its first second' => [$at('2027-03-29T06:00:00+02:00'), '2027-03-29T18:30:00+02:00', '2027-03-28T22:00:00+00:00', false];
        $autumn = [$at('2027-10-31T06:00:00+01:00'), '2027-10-31T18:30:00+01:00'];
        yield 'summer time ends, the last second before the day' => [...$autumn, '2027-10-30T21:59:59+00:00', true];
        yield 'summer time ends, the first second of the day' => [...$autumn, '2027-10-30T22:00:00+00:00', false];
        yield 'day after summer time ended, last second before it' => [$at('2027-11-01T06:00:00+01:00'), '2027-11-01T18:30:00+01:00', '2027-10-31T22:59:59+00:00', true];
        yield 'day after summer time ended, its first second' => [$at('2027-11-01T06:00:00+01:00'), '2027-11-01T18:30:00+01:00', '2027-10-31T23:00:00+00:00', false];

        // without a print time the wished day counts, also past midnight
        foreach ([
            'no print time' => [],
            'print time null' => $at(null),
            'print time empty' => $at(''),
            'print time in words' => $at('gestern'),
            'print time PHP reads as a date' => $at('yesterday'),
            'print time without an offset' => $at('2027-01-01T06:00:00'),
            'print time on a day that does not exist' => $at('2026-02-30T06:00:00+01:00'),
            'print time a list' => $at(['2027-01-01T06:00:00+01:00']),
        ] as $name => $printAt) {
            yield $name.', before the wished day' => [$printAt, '2027-01-02T00:30:00+01:00', '2027-01-01T23:59:59+01:00', true];
            yield $name.', on the wished day' => [$printAt, '2027-01-02T00:30:00+01:00', '2027-01-02T00:00:00+01:00', false];
        }
    }

    /** Size and reverse colours end with the block: without it, the receipt is the one of an order for today. */
    #[DataProvider('blocks')]
    public function testNothingButTheBlockIsDifferent(string $printedAt, string $block): void
    {
        $orderedAt = '2027-01-01T11:00:00+00:00';
        $receipt = $this->receipt($orderedAt, ['shopbite_wished_at' => '2027-01-02T18:30:00+01:00'], $printedAt);

        $block = "\x1DB\x01".$block."\x1DB\x00\n\x1D!\x01\n";
        self::assertSame(1, substr_count($receipt, $block));
        self::assertSame($this->receipt($orderedAt, null, $printedAt), str_replace($block, '', $receipt));
    }

    /** @return iterable<string, array{string, string}> */
    public static function blocks(): iterable
    {
        yield 'printed on the day' => ['2027-01-02T12:00:00+01:00', "    VORBESTELLUNG    \n   Sa 02.01. 18:30   "];
        yield 'printed before' => ['2027-01-01T12:00:00+01:00', "     NICHT HEUTE     \n    VORBESTELLUNG    \n   Sa 02.01. 18:30   "];
    }

    #[DataProvider('unchanged')]
    public function testEveryOtherReceiptStaysByteForByteAsItIs(string $orderedAt, mixed $customFields): void
    {
        foreach (['2026-12-31T12:00:00+01:00', '2027-01-01T12:00:00+01:00', '2028-01-01T12:00:00+01:00'] as $printedAt) {
            self::assertSame($this->receipt($orderedAt, null), $this->receipt($orderedAt, $customFields, $printedAt));
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function unchanged(): iterable
    {
        yield 'same day' => ['2027-01-01T11:00:00+00:00', ['shopbite_wished_at' => '2027-01-01T18:30:00+01:00']];
        yield 'same day in the shop, other day in UTC' => ['2027-01-01T23:30:00+00:00', ['shopbite_wished_at' => '2027-01-02T18:30:00+01:00']];
        yield 'same day, summer time began in between' => ['2027-03-27T23:30:00+00:00', ['shopbite_wished_at' => '2027-03-28T18:30:00+02:00']];
        yield 'same day, summer time ended in between' => ['2027-10-30T22:30:00+00:00', ['shopbite_wished_at' => '2027-10-31T23:30:00+01:00']];
        yield 'other fields only' => ['2027-01-01T11:00:00+00:00', ['shopbite_print_at' => '2027-01-02T17:00:00+01:00']];
        yield 'null' => ['2027-01-01T11:00:00+00:00', ['shopbite_wished_at' => null]];
        yield 'empty' => ['2027-01-01T11:00:00+00:00', ['shopbite_wished_at' => '']];
        yield 'unreadable' => ['2027-01-01T11:00:00+00:00', ['shopbite_wished_at' => 'morgen']];
        yield 'a list' => ['2027-01-01T11:00:00+00:00', ['shopbite_wished_at' => ['a']]];
    }

    /** @param array<string, mixed>|null $customFields */
    private function receipt(string $orderedAt, ?array $customFields, string $printedAt = '2027-01-01T12:00:00+00:00'): string
    {
        $clock = new MockClock($printedAt);
        $shopware = new FakeShopware();
        $shopware->add('10001', $customFields, $orderedAt);
        $repository = new OrderRepository($shopware, $clock);

        (new PrintProcessor('file://php://memory', '/receipts/', $this->projectDir, $repository, $clock))(
            $repository->getByOrderNumber('10001'),
            false,
        );

        return (string) file_get_contents((glob($this->projectDir.'/receipts/*.txt') ?: [''])[0]);
    }
}
