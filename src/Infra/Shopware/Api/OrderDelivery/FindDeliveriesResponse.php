<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\Shopware\Api\OrderDelivery;

use Psl\Type\TypeInterface;
use Veliu\OrderPrinter\Domain\Api\ApiResponseInterface;
use Veliu\OrderPrinter\Domain\Api\ResponseInterface;
use Veliu\OrderPrinter\Infra\Shopware\OrderStateEnum;
use Veliu\OrderPrinter\Infra\Shopware\ResponseObject\CalculatedPrice;
use Veliu\OrderPrinter\Infra\Shopware\ResponseObject\Order;
use Veliu\OrderPrinter\Infra\Shopware\ResponseObject\OrderDelivery;

use function Psl\Type\shape;
use function Psl\Type\uint;
use function Psl\Type\vec;

/**
 * @implements ResponseInterface<FindDeliveriesResponse>
 */
final readonly class FindDeliveriesResponse implements ResponseInterface
{
    /**
     * @param OrderDelivery[] $deliveries
     *
     * @psalm-param list<OrderDelivery> $deliveries
     */
    public function __construct(
        public array $deliveries,
    ) {
    }

    #[\Override]
    public static function fromResponse(ApiResponseInterface $response): self
    {
        return self::fromArray($response->getBody());
    }

    #[\Override]
    public static function fromArray(array $array): self
    {
        $data = self::type()->coerce($array);

        return new self(array_map([OrderDelivery::class, 'fromArray'], $data['data']));
    }

    #[\Override]
    public static function type(): TypeInterface
    {
        return shape([
            'total' => uint(),
            'data' => vec(OrderDelivery::arrayShape()),
        ], allowUnknownFields: true);
    }

    /**
     * The delivery of the order. Shopware stores a discount on the shipping costs as a further delivery
     * with negative costs, so the costs of all deliveries of the order are added up.
     *
     * @param string|null $requestedAt the print request the caller wants to answer
     */
    public function first(?string $requestedAt = null): ?OrderDelivery
    {
        $order = $this->order($requestedAt);
        if (null === $order) {
            return null;
        }

        $deliveries = array_values(array_filter($this->deliveries, static fn (OrderDelivery $delivery) => $delivery->order->id === $order->id));
        $delivery = array_find($deliveries, static fn (OrderDelivery $delivery) => $delivery->shippingCosts->totalPrice >= 0) ?? $deliveries[0];
        $shippingCosts = array_sum(array_map(static fn (OrderDelivery $delivery) => $delivery->shippingCosts->totalPrice, $deliveries));

        return new OrderDelivery(
            new CalculatedPrice((float) $shippingCosts),
            $delivery->shippingOrderAddress,
            $delivery->order,
            $delivery->shippingMethod,
        );
    }

    /** @return int how many orders share the number that was asked for */
    public function countOrders(): int
    {
        return \count(array_unique(array_map(static fn (OrderDelivery $delivery) => $delivery->order->id, $this->deliveries)));
    }

    /**
     * Shopware does not enforce unique order numbers. A request gets the order it was made for. Everything
     * else gets an open order, because its receipt is still missing: the one due first, the others follow
     * once it is in progress. Without an open one, a pending request tells which receipt is wanted.
     */
    private function order(?string $requestedAt): ?Order
    {
        $orders = array_map(static fn (OrderDelivery $delivery) => $delivery->order, $this->deliveries);
        $requested = array_find($orders, static fn (Order $order) => null !== $order->printRequestedAt);
        if (null !== $requestedAt) {
            return array_find($orders, static fn (Order $order) => $requestedAt === $order->printRequestedAt) ?? $requested ?? $orders[0] ?? null;
        }

        $open = array_values(array_filter($orders, static fn (Order $order) => OrderStateEnum::OPEN === $order->stateMachineState->technicalName));
        // requested, or without a print time: due at once
        $dueAt = static fn (Order $order): int => null !== $order->printRequestedAt ? 0 : $order->printAt?->getTimestamp() ?? 0;
        usort($open, static fn (Order $a, Order $b) => $dueAt($a) <=> $dueAt($b));

        return $open[0] ?? $requested ?? $orders[0] ?? null;
    }
}
