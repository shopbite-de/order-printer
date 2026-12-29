<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Order;

use Veliu\OrderPrinter\Domain\Address\Address;

final readonly class Order
{
    /**
     * @param OrderItem[] $items
     *
     * @psalm-param non-empty-string $identifier
     * @psalm-param non-empty-string $number
     * @psalm-param non-empty-string|null $customerComment
     * @psalm-param non-empty-string $totalPrice
     * @psalm-param non-empty-string $shippingCost
     * @psalm-param non-empty-list<OrderItem> $items
     * @psalm-param non-empty-string $shippingMethodName
     * @psalm-param non-empty-string|null $printRequestedAt
     */
    public function __construct(
        public string $identifier,
        public string $number,
        public ?string $customerComment,
        public string $totalPrice,
        public string $shippingCost,
        public Address $address,
        public array $items,
        public bool $isNew,
        public string $shippingMethodName,
        public \DateTimeImmutable $createdAt,
        // pickup in the restaurant: the receipt has no delivery address
        public bool $isPickup,
        // the moment the guest wants the food, only set for an order placed for a certain time
        public ?\DateTimeImmutable $wishedAt = null,
        // "Jetzt drucken" from the backoffice, not printed since; the time as Shopware returns it
        public ?string $printRequestedAt = null,
        // open, but its receipt is not due yet: the poll queues it when it is
        public bool $isWaiting = false,
        // the moment the receipt is due, null when the order has none or one nobody can read
        public ?\DateTimeImmutable $printAt = null,
    ) {
    }
}
