<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Veliu\OrderPrinter\Domain\Api\ApiResponse;
use Veliu\OrderPrinter\Domain\Api\ClientInterface;
use Veliu\OrderPrinter\Infra\EscPos\PrintProcessor;
use Veliu\OrderPrinter\Infra\Shopware\OrderRepository;

/**
 * From the answer of the Admin API to the paper: whatever Shopware can store in an order, the kitchen
 * gets a receipt. The lines have the shape Shopware writes (PromotionItemBuilder, LineItemTransformer).
 */
final class UnusualOrderReceiptTest extends TestCase
{
    private const string DIVIDER = '------------------------------------------';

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

    public function testPromotionWithACodeStandsApartFromTheDishes(): void
    {
        $body = $this->body([$this->promotion('Sommerrabatt', -5, 'SOMMER5'), $this->dish()], 9.5);

        self::assertSame([
            '1x Pizza Salami +Käse              12,00 €',
            self::DIVIDER,
            '1x Sommerrabatt                    -5,00 €',
            self::DIVIDER,
            'Lieferkosten:                       2,50 €',
            'Gesamt:                             9,50 €',
        ], $this->printedLines($body));
    }

    public function testAutomaticPromotion(): void
    {
        $body = $this->body([$this->dish(), $this->promotion('10 % ab 10 Euro', -1.2, '')], 13.3);

        self::assertSame([
            '1x Pizza Salami +Käse              12,00 €',
            self::DIVIDER,
            '1x 10 % ab 10 Euro                 -1,20 €',
            self::DIVIDER,
            'Lieferkosten:                       2,50 €',
            'Gesamt:                            13,30 €',
        ], $this->printedLines($body));
    }

    /**
     * Shopware stores a discount on the shipping costs as a line of 0.00 and a second delivery with
     * negative costs. The API returns the deliveries in no particular order.
     */
    #[DataProvider('deliveryOrders')]
    public function testShippingDiscountLowersTheShippingCosts(bool $discountFirst): void
    {
        $body = $this->body([$this->dish(), $this->promotion('Gratis Lieferung', 0, 'FREI')], 12);
        $discount = $body['data'][0];
        $discount['shippingCosts'] = ['totalPrice' => -2.5];
        $body['data'] = $discountFirst ? [$discount, $body['data'][0]] : [$body['data'][0], $discount];
        $body['total'] = 2;

        self::assertSame([
            '1x Pizza Salami +Käse              12,00 €',
            self::DIVIDER,
            '1x Gratis Lieferung                 0,00 €',
            self::DIVIDER,
            'Lieferkosten:                       0,00 €',
            'Gesamt:                            12,00 €',
        ], $this->printedLines($body));
    }

    /** @return iterable<string, array{bool}> */
    public static function deliveryOrders(): iterable
    {
        yield 'discount last' => [false];
        yield 'discount first' => [true];
    }

    /** @param array<string, mixed> $line */
    #[DataProvider('otherLines')]
    public function testAnyOtherLineIsPrintedWithLabelQuantityAndAmount(array $line, string $expected): void
    {
        $line += ['id' => 'other', 'parentId' => null];

        self::assertContains($expected, $this->printedLines($this->body([$this->dish(), $line], 20)));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function otherLines(): iterable
    {
        yield 'credit' => [
            ['type' => 'credit', 'label' => 'Gutschrift', 'quantity' => 1, 'totalPrice' => -3.0, 'payload' => []],
            '1x Gutschrift                      -3,00 €',
        ];
        yield 'custom without a payload' => [
            ['type' => 'custom', 'label' => 'Besteck', 'quantity' => 2, 'totalPrice' => 1, 'payload' => null],
            '2x Besteck                          1,00 €',
        ];
        yield 'payload missing in the answer' => [
            ['type' => 'custom', 'label' => 'Besteck', 'quantity' => 2, 'totalPrice' => 1],
            '2x Besteck                          1,00 €',
        ];
        yield 'type of another plugin' => [
            ['type' => 'acme_deposit', 'label' => 'Pfand', 'quantity' => 3, 'totalPrice' => 0.75, 'payload' => ['acme' => true]],
            '3x Pfand                            0,75 €',
        ];
        yield 'no type' => [
            ['type' => null, 'label' => 'Pfand', 'quantity' => 3, 'totalPrice' => 0.75, 'payload' => []],
            '3x Pfand                            0,75 €',
        ];
        yield 'dish without a product number' => [
            ['type' => 'product', 'label' => 'Tagessuppe', 'quantity' => 1, 'totalPrice' => 4.5, 'payload' => ['stock' => 1]],
            '1x Tagessuppe                       4,50 €',
        ];
        yield 'dish to print by number, without a number' => [
            ['type' => 'product', 'label' => 'Tagessuppe +Brot', 'quantity' => 1, 'totalPrice' => 4.5, 'payload' => ['productNumber' => null, 'shopbite_receipt_print_type' => 'number']],
            '1x Tagessuppe +Brot                 4,50 €',
        ];
        yield 'unknown print type' => [
            ['type' => 'product', 'label' => 'Tagessuppe', 'quantity' => 1, 'totalPrice' => 4.5, 'payload' => ['productNumber' => '7', 'shopbite_receipt_print_type' => '']],
            '1x Tagessuppe                       4,50 €',
        ];
        yield 'empty label' => [
            ['type' => 'product', 'label' => '', 'quantity' => 1, 'totalPrice' => 4.5, 'payload' => ['productNumber' => '7']],
            '1x 7                                4,50 €',
        ];
        yield 'quantity 0' => [
            ['type' => 'custom', 'label' => 'Serviette', 'quantity' => 0, 'totalPrice' => 0, 'payload' => []],
            '0x Serviette                        0,00 €',
        ];
        yield 'characters the printer does not have' => [
            ['type' => 'custom', 'label' => 'Suppe 🍜 寿司', 'quantity' => 1, 'totalPrice' => 1, 'payload' => []],
            '1x Suppe ? ??                       1,00 €',
        ];
    }

    /** The extras of a dish are children of its container; the container already names them. */
    public function testExtrasInsideADishNextToAPromotion(): void
    {
        $body = $this->body([
            $this->dish(),
            ['id' => 'pizza', 'parentId' => 'dish', 'type' => 'product', 'label' => 'Pizza Salami', 'quantity' => 1, 'totalPrice' => 10.5, 'payload' => ['productNumber' => '26']],
            ['id' => 'cheese', 'parentId' => 'dish', 'type' => 'product', 'label' => 'Käse', 'quantity' => 1, 'totalPrice' => 1.5, 'payload' => []],
            ['id' => 'note', 'parentId' => 'dish', 'type' => 'custom', 'label' => 'Gut durch', 'quantity' => 1, 'totalPrice' => 0, 'payload' => null],
            $this->promotion('Sommerrabatt', -5, 'SOMMER5'),
        ], 9.5);

        self::assertSame([
            '1x Pizza Salami +Käse              12,00 €',
            self::DIVIDER,
            '1x Sommerrabatt                    -5,00 €',
            self::DIVIDER,
            'Lieferkosten:                       2,50 €',
            'Gesamt:                             9,50 €',
        ], $this->printedLines($body));
    }

    public function testOrderWithOnlyADiscountLine(): void
    {
        self::assertSame([
            '1x Sommerrabatt                    -5,00 €',
            self::DIVIDER,
            'Lieferkosten:                       2,50 €',
            'Gesamt:                            -2,50 €',
        ], $this->printedLines($this->body([$this->promotion('Sommerrabatt', -5, 'SOMMER5')], -2.5)));
    }

    public function testDiscountLabelCarriesNoPrinterCommands(): void
    {
        $label = "Rabatt\x1Bp\x00\x19\x19 \x1DV\x00Juli\n\x07";
        $receipt = $this->receipt($this->body([$this->dish(), $this->promotion($label, -5, 'SOMMER5')], 9.5));

        self::assertContains('1x Rabatt Juli                     -5,00 €', self::lines($receipt));
        self::assertStringNotContainsString("\x1Bp", $receipt);
        self::assertSame(1, substr_count($receipt, "\x1DV"), 'only the cut at the end');
    }

    /** Reverse colours mark the removed and added ingredients of a dish, not words in the name of a discount. */
    #[DataProvider('discountNames')]
    public function testDiscountNameIsNotHighlighted(string $name, string $firstLine): void
    {
        $dish = ['label' => 'Pizza Salami +Käse -Zwiebeln'] + $this->dish();
        $receipt = $this->receipt($this->body([$dish, $this->promotion($name, -1.2, 'ZEHN')], 13.3));

        self::assertContains($firstLine, self::lines($receipt));
        self::assertSame(2, substr_count($receipt, "\x1DB\x01"), 'only the two ingredients of the dish');
        self::assertStringContainsString("\x1DB\x01-Zwiebeln\x1DB\x00", $receipt);
    }

    /** @return iterable<string, array{string, string}> */
    public static function discountNames(): iterable
    {
        yield 'minus' => ['-10% Rabatt', '1x -10% Rabatt                     -1,20 €'];
        yield 'plus' => ['+1 Getränk gratis', '1x +1 Getränk gratis               -1,20 €'];
        yield 'wrapped' => ['-10% Rabatt auf alle Pizzen und -5% auf alle Getränke', '1x -10% Rabatt auf alle Pizzen und -1,20 €'];
    }

    /** Shopware's customerComment allows the empty string. */
    public function testEmptyCustomerComment(): void
    {
        $body = $this->body([$this->dish()], 14.5);
        $body['data'][0]['order']['customerComment'] = '';

        self::assertCount(4, $this->printedLines($body));
    }

    /** A number range pattern may contain a slash; the receipt copy must not need a directory for it. */
    public function testOrderNumberWithASlash(): void
    {
        $body = $this->body([$this->dish()], 14.5);
        $body['data'][0]['order']['orderNumber'] = '2026/10001';

        self::assertStringContainsString('Bestellnummer: 2026/10001', $this->receipt($body));
        self::assertFileExists($this->projectDir.'/receipts/2026-10001_2026-01-01_12-00-00.txt');
    }

    /** "Jetzt drucken" for an order in a state another plugin added. */
    public function testOrderInACustomState(): void
    {
        $body = $this->body([$this->dish()], 14.5);
        $body['data'][0]['order']['stateMachineState']['technicalName'] = 'ready_for_pickup';

        self::assertCount(4, $this->printedLines($body));
    }

    /** @return array<string, mixed> */
    private function dish(): array
    {
        return [
            'id' => 'dish',
            'parentId' => null,
            'type' => 'container',
            'label' => 'Pizza Salami +Käse',
            'quantity' => 1,
            'totalPrice' => 12,
            'payload' => ['productNumber' => '26'],
        ];
    }

    /** @return array<string, mixed> */
    private function promotion(string $name, float|int $amount, string $code): array
    {
        return [
            'id' => '019f0000000070008000000000000001',
            'parentId' => null,
            'type' => 'promotion',
            'label' => $name,
            'quantity' => 1,
            'totalPrice' => $amount,
            'payload' => [
                'promotionId' => '019f0000000070008000000000000002',
                'hasPersonaRestriction' => false,
                'conditionRuleIds' => [],
                'priority' => 1,
                'discountId' => '019f0000000070008000000000000003',
                'discountType' => 'absolute',
                'code' => $code,
                'value' => '5',
                'promotionCodeType' => '' === $code ? 'global' : 'fixed',
                'maxValue' => '',
                'discountScope' => 'cart',
                'groupId' => '',
                'filter' => ['sorterKey' => null, 'applierKey' => null, 'usageKey' => null, 'pickerKey' => null],
                'exclusions' => [],
                'preventCombination' => false,
                'composition' => [['id' => 'dish', 'quantity' => 1, 'discount' => 5]],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $lineItems
     *
     * @return array<string, mixed>
     */
    private function body(array $lineItems, float $total): array
    {
        return ['total' => 1, 'data' => [[
            'id' => 'delivery',
            'order' => [
                'id' => 'order',
                'orderNumber' => '10003',
                'amountTotal' => $total,
                'customerComment' => null,
                'createdAt' => '2026-01-01T12:00:00+00:00',
                'stateMachineState' => ['technicalName' => 'open'],
                'lineItems' => $lineItems,
            ],
            'shippingCosts' => ['totalPrice' => 2.5],
            'shippingMethod' => ['name' => 'Lieferung', 'customFields' => null],
            'shippingOrderAddress' => [
                'firstName' => 'Max',
                'lastName' => 'Muster',
                'street' => 'Hauptstr. 1',
                'city' => 'Musterstadt',
                'phoneNumber' => null,
                'additionalAddressLine1' => null,
            ],
        ]]];
    }

    /**
     * What stands below the address: the lines of the order and the totals.
     *
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private function printedLines(array $body): array
    {
        $lines = self::lines($this->receipt($body));
        $dividers = array_keys($lines, self::DIVIDER, true);

        return array_slice($lines, $dividers[1] + 1);
    }

    /** @return list<string> */
    private static function lines(string $receipt): array
    {
        $text = (string) preg_replace('/\x1B@|\x1B[atEd].|\x1D[!B].|\x1DV../s', '', $receipt);
        // the printer writes the euro sign in ISO 8859-7 (0xA4) and umlauts in CP437, which CP858 contains
        $text = (string) iconv('CP858', 'UTF-8', str_replace("\xA4", "\xD5", $text));

        return array_values(array_filter(explode("\n", $text), static fn (string $line) => '' !== $line));
    }

    /** @param array<string, mixed> $body */
    private function receipt(array $body): string
    {
        $client = self::createStub(ClientInterface::class);
        // the client decodes JSON: 12.0 arrives as an integer, as from Shopware
        $client->method('request')->willReturn(new ApiResponse(200, json_decode((string) json_encode($body, \JSON_INVALID_UTF8_SUBSTITUTE), true)));
        $repository = new OrderRepository($client, new MockClock('2026-01-01 12:00:00', 'UTC'));

        (new PrintProcessor('file://php://memory', '/receipts/', $this->projectDir, $repository, new MockClock('2026-01-01 12:00:00', 'UTC')))(
            $repository->getByOrderNumber('10003'),
            false,
        );

        return (string) file_get_contents((glob($this->projectDir.'/receipts/*.txt') ?: [''])[0]);
    }
}
