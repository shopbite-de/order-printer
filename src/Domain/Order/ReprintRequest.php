<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Order;

/**
 * "Jetzt drucken" from the backoffice: the order custom field shopbite_print_requested_at is
 * newer than shopbite_printed_at. The timestamp identifies the request, so one request prints
 * once and a new one prints again.
 */
final readonly class ReprintRequest
{
    /** Requests older than this are ignored: a forgotten one never prints days later. */
    public const string WINDOW = 'PT24H';

    /**
     * @param bool $isOpen the order is still in state "open"
     *
     * @psalm-param non-empty-string $orderNumber
     * @psalm-param non-empty-string $requestedAt
     */
    public function __construct(
        public string $orderNumber,
        public string $requestedAt,
        public bool $isOpen = false,
    ) {
    }
}
