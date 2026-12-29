<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Order;

use Veliu\OrderPrinter\Domain\Address\Address;

final readonly class Order
{
    /** The kitchen wants the receipt this long before it has to start, like the plugin that writes the print time. */
    private const int KITCHEN_MINUTES = 60;

    /** The longest lead time that is allowed for. The order does not carry its own, and the role may not read it. */
    private const int LEAD_TIME_MINUTES = 120;

    /**
     * An error is written only when a job is given up, about every 31 minutes, longer when many orders wait for a
     * gateway that does not answer (5 seconds each). So the last quiet one must be this long before the limit.
     */
    private const int RETRY_MINUTES = 45;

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

    /**
     * Whether nobody needs the receipt yet, so a network printer that is off is no fault. The receipt of an order
     * for a later day is due at 06:00, hours before most kitchens switch their printer on.
     *
     * | Order                                                   | Can wait                                       |
     * | ------------------------------------------------------- | ---------------------------------------------- |
     * | for a later day (print time and wished time)            | until 3:45 h before the wished time            |
     * | the same, "Jetzt drucken" pending                       | no, somebody waits for it                      |
     * | for today (neither), or one of the two cannot be read   | no                                             |
     *
     * 3:45 h: the longest lead time, KITCHEN_MINUTES and RETRY_MINUTES. So the error is normally in the log 3
     * hours before the wished time; many waiting orders and a gateway that does not answer stretch the retries. With a
     * longer lead time than LEAD_TIME_MINUTES it may come after the kitchen wants the receipt.
     */
    public function canWaitForPrinter(\DateTimeImmutable $now): bool
    {
        return null !== $this->printAt && null !== $this->wishedAt && null === $this->printRequestedAt
            && $now->getTimestamp() < $this->wishedAt->getTimestamp() - 60 * (self::LEAD_TIME_MINUTES + self::KITCHEN_MINUTES + self::RETRY_MINUTES);
    }
}
