<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Unit\Infra\Shopware\Api\OrderDelivery;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Veliu\OrderPrinter\Infra\Shopware\Api\OrderDelivery\FindDeliveriesResponse;

#[CoversClass(FindDeliveriesResponse::class)]
final class FindDeliveriesResponseTest extends TestCase
{
    /** Address, costs and discount belong to one order, also when Shopware mixes the deliveries of two. */
    public function testDeliveriesOfTwoOrdersWithOneNumberAreNotMixed(): void
    {
        $response = FindDeliveriesResponse::fromArray(['total' => 4, 'data' => [
            self::delivery('closed', 'completed', 9, 'Old street'),
            self::delivery('open', 'open', -2, 'Discount'),
            self::delivery('open', 'open', 5, 'New street'),
            self::delivery('closed', 'completed', -1, 'Discount'),
        ]]);

        $delivery = $response->first(new \DateTimeImmutable());

        self::assertSame('open', $delivery?->order->id);
        self::assertSame('New street', $delivery->shippingOrderAddress->street);
        self::assertSame(3.0, $delivery->shippingCosts->totalPrice);
        self::assertSame(2, $response->countOrders());
    }

    public function testNoDelivery(): void
    {
        self::assertNull(FindDeliveriesResponse::fromArray(['total' => 0, 'data' => []])->first(new \DateTimeImmutable()));
    }

    private static function delivery(string $id, string $state, int $costs, string $street): array
    {
        return [
            'shippingMethod' => ['name' => 'Lieferung'],
            'shippingCosts' => ['totalPrice' => $costs],
            'shippingOrderAddress' => ['firstName' => 'Max', 'lastName' => 'Muster', 'street' => $street, 'city' => 'Musterstadt', 'phoneNumber' => null, 'additionalAddressLine1' => null],
            'order' => [
                'id' => $id,
                'orderNumber' => '10001',
                'amountTotal' => 12,
                'createdAt' => '2027-01-01T11:00:00.000+00:00',
                'stateMachineState' => ['technicalName' => $state],
                'lineItems' => [['id' => 'l', 'parentId' => null, 'type' => 'container', 'label' => 'Pizza Salami', 'quantity' => 1, 'totalPrice' => 12, 'payload' => ['productNumber' => '26']]],
            ],
        ];
    }
}
