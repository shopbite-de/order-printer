<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Order;

/**
 * An order in state "open" as the poll sees it: its number and whether the kitchen needs the receipt
 * now. Everything unclear prints at once: a receipt that comes too early costs less than a lost one.
 */
final readonly class OpenOrder
{
    /**
     * @param mixed                   $printAt          custom field shopbite_print_at as Shopware returns it
     * @param \DateTimeImmutable|null $printRequestedAt "Jetzt drucken" from the backoffice, not printed since
     *
     * @psalm-param non-empty-string $number
     */
    public function __construct(
        public string $number,
        public mixed $printAt = null,
        public ?\DateTimeImmutable $printRequestedAt = null,
    ) {
    }

    /**
     * @param \DateTimeImmutable|null $queuedAt when the poll queued the job that asks. A request that was young enough
     *                                          then does not run out while the job waits for the printer.
     */
    public function isDue(\DateTimeImmutable $now, ?\DateTimeImmutable $queuedAt = null): bool
    {
        $printAt = Moment::parse($this->printAt);

        return null === $printAt || $printAt <= $now || $this->isRequested($queuedAt ?? $now);
    }

    private function isRequested(\DateTimeImmutable $now): bool
    {
        return null !== $this->printRequestedAt
            && $this->printRequestedAt >= $now->sub(new \DateInterval(ReprintRequest::WINDOW));
    }

    public function hasUnreadablePrintAt(): bool
    {
        return !Moment::isEmpty($this->printAt) && null === Moment::parse($this->printAt);
    }
}
