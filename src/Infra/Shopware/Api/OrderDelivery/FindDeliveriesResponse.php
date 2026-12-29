<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\Shopware\Api\OrderDelivery;

use Psl\Type\TypeInterface;
use Veliu\OrderPrinter\Domain\Api\ApiResponseInterface;
use Veliu\OrderPrinter\Domain\Api\ResponseInterface;
use Veliu\OrderPrinter\Domain\Order\Moment;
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
     * @param string|null             $requestedAt the print request the caller wants to answer
     * @param \DateTimeImmutable|null $queuedAt    when the poll queued the job, null for a print by hand
     */
    public function first(\DateTimeImmutable $now, ?string $requestedAt = null, ?\DateTimeImmutable $queuedAt = null): ?OrderDelivery
    {
        $order = $this->order($now, $requestedAt, $queuedAt);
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
     * else gets an open order, because its receipt is still missing; further ones follow once it is in
     * progress. Without an open one, a pending request tells which receipt is wanted. An order that waits
     * for its print time comes last, the one that is due first before the others. Only a job of the poll gets
     * it before a closed one: it prints neither, and the waiting one is the reason to name in the log.
     */
    private function order(\DateTimeImmutable $now, ?string $requestedAt, ?\DateTimeImmutable $queuedAt): ?Order
    {
        $orders = array_map(static fn (OrderDelivery $delivery) => $delivery->order, $this->deliveries);
        if (null !== $requestedAt && null !== $own = array_find($orders, static fn (Order $order) => $requestedAt === $order->printRequestedAt)) {
            return $own;
        }

        $waiting = array_values(array_filter($orders, static fn (Order $order) => $order->isWaiting($now, $queuedAt)));
        usort($waiting, static fn (Order $a, Order $b) => Moment::parse($a->printAt) <=> Moment::parse($b->printAt));
        $others = array_values(array_filter($orders, static fn (Order $order) => !$order->isWaiting($now, $queuedAt)));
        $open = null === $requestedAt ? array_find($others, static fn (Order $order) => $order->isOpen()) : null;

        return $open
            ?? array_find($others, static fn (Order $order) => null !== $order->printRequestedAt)
            ?? (null === $queuedAt ? $others[0] ?? $waiting[0] ?? null : $waiting[0] ?? $others[0] ?? null);
    }
}
