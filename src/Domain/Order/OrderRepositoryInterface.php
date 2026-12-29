<?php

namespace Veliu\OrderPrinter\Domain\Order;

use Veliu\OrderPrinter\Domain\Order\Exception\OrderNotFound;

/**
 * @psalm-api
 */
interface OrderRepositoryInterface
{
    /**
     * When several orders share the number: the one with the given print request, else one in state "open"
     * whose receipt is due. The order may be one that waits (Order::$isWaiting).
     *
     * @param string|null $requestedAt the print request ("Jetzt drucken") the caller wants to answer
     * @param float|null  $queuedFor   seconds since the poll queued the job, null for a print by hand
     *
     * @psalm-param non-empty-string $number
     *
     * @throws OrderNotFound
     */
    public function getByOrderNumber(string $number, ?string $requestedAt = null, ?float $queuedFor = null): Order;

    /**
     * Numbers of the orders in state "open" whose receipt is due, oldest first. An order that waits
     * for its print time (custom field shopbite_print_at) is left out until then.
     *
     * May fetch further pages while it is iterated: when that fails, the numbers returned before
     * are valid.
     *
     * @return iterable<string>
     *
     * @psalm-return iterable<non-empty-string>
     */
    public function findNewNumbers(): iterable;

    public function markInProgress(Order $order): void;

    /**
     * Orders the backoffice asked to print again ("Jetzt drucken") that are not printed since.
     *
     * @psalm-return list<ReprintRequest>
     */
    public function findReprintRequests(): array;

    /** Stores when the receipt of the order was printed (custom field shopbite_printed_at). */
    public function markPrinted(Order $order): void;
}
