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

/** The line with day and time on the receipt of an order for another day (custom field shopbite_wished_at). */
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

    #[DataProvider('otherDays')]
    public function testAnotherDayStandsOnTheReceipt(string $orderedAt, string $wishedAt, string $expected): void
    {
        $receipt = $this->receipt($orderedAt, ['shopbite_wished_at' => $wishedAt]);

        self::assertStringContainsString("\x1DB\x01 ".$expected." \x1DB\x00\n", $receipt, 'one line in reverse colours');
        self::assertSame(1, substr_count($receipt, 'VORBESTELLUNG'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function otherDays(): iterable
    {
        yield 'next day' => ['2027-01-01T18:00:00+00:00', '2027-01-02T18:30:00+01:00', 'VORBESTELLUNG Sa 02.01. 18:30'];
        yield 'UTC, as Shopware returns a date field' => ['2027-01-01T18:00:00+00:00', '2027-01-02T17:30:00.000+00:00', 'VORBESTELLUNG Sa 02.01. 18:30'];
        yield 'ordered minutes before midnight' => ['2027-01-01T22:50:00+00:00', '2027-01-02T00:10:00+01:00', 'VORBESTELLUNG Sa 02.01. 00:10'];
        yield 'same UTC day, next day in the shop' => ['2027-01-01T12:00:00+00:00', '2027-01-01T23:30:00+00:00', 'VORBESTELLUNG Sa 02.01. 00:30'];
        yield 'ordered in winter time for summer time' => ['2027-03-27T12:00:00+00:00', '2027-03-28T16:30:00+00:00', 'VORBESTELLUNG So 28.03. 18:30'];
        yield 'ordered in summer time for winter time' => ['2027-10-30T12:00:00+00:00', '2027-10-31T17:30:00+00:00', 'VORBESTELLUNG So 31.10. 18:30'];
        yield 'every weekday: Monday' => ['2027-01-01T12:00:00+00:00', '2027-01-04T18:30:00+01:00', 'VORBESTELLUNG Mo 04.01. 18:30'];
        yield 'every weekday: Tuesday' => ['2027-01-01T12:00:00+00:00', '2027-01-05T18:30:00+01:00', 'VORBESTELLUNG Di 05.01. 18:30'];
        yield 'every weekday: Wednesday' => ['2027-01-01T12:00:00+00:00', '2027-01-06T18:30:00+01:00', 'VORBESTELLUNG Mi 06.01. 18:30'];
        yield 'every weekday: Thursday' => ['2027-01-01T12:00:00+00:00', '2027-01-07T18:30:00+01:00', 'VORBESTELLUNG Do 07.01. 18:30'];
        yield 'every weekday: Friday' => ['2027-01-01T12:00:00+00:00', '2027-01-08T18:30:00+01:00', 'VORBESTELLUNG Fr 08.01. 18:30'];
    }

    #[DataProvider('unchanged')]
    public function testEveryOtherReceiptStaysByteForByteAsItIs(string $orderedAt, mixed $customFields): void
    {
        self::assertSame($this->receipt($orderedAt, null), $this->receipt($orderedAt, $customFields));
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
    private function receipt(string $orderedAt, ?array $customFields): string
    {
        $shopware = new FakeShopware();
        $shopware->add('10001', $customFields, $orderedAt);
        $repository = new OrderRepository($shopware, new MockClock('2027-01-01 12:00:00', 'UTC'));

        (new PrintProcessor('file://php://memory', '/receipts/', $this->projectDir, $repository))(
            $repository->getByOrderNumber('10001'),
            false,
        );

        return (string) file_get_contents((glob($this->projectDir.'/receipts/*.txt') ?: [''])[0]);
    }
}
