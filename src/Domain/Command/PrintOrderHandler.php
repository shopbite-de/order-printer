<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Command;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\DeduplicateStamp;
use Veliu\OrderPrinter\Domain\Order\Exception\OrderNotFound;
use Veliu\OrderPrinter\Domain\Order\Exception\ReceiptCanWait;
use Veliu\OrderPrinter\Domain\Order\OrderRepositoryInterface;
use Veliu\OrderPrinter\Domain\Service\PrinterUnreachable;
use Veliu\OrderPrinter\Domain\Service\PrintOrderProcessorInterface;

/** @psalm-api */
#[AsMessageHandler]
final readonly class PrintOrderHandler
{
    /**
     * A "Jetzt drucken" request prints at most once, even if storing the print time in Shopware
     * keeps failing (the request would then look pending to every poll). Longer than the 24 h
     * the poll looks back for requests.
     */
    public const float REPRINT_LOCK_TTL = 90000.0;

    /**
     * While it prints, the request is locked for a short time only: a process that is killed cannot
     * release the lock, and the request must not count as done without a receipt. Well above the
     * slowest attempt: 5 s to connect, 60 s for the printer to take the data, and three requests to
     * Shopware (new token, state, print time) that give up after 60 s without an answer.
     */
    public const float PRINTING_LOCK_TTL = 600.0;

    public function __construct(
        private OrderRepositoryInterface $orderRepository,
        private PrintOrderProcessorInterface $printOrderProcessor,
        private LoggerInterface $logger = new NullLogger(),
        private ?LockFactory $lockFactory = null,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * The deduplication key tells who queued the job: the poll, because the order was open, uses the key
     * of the order, a request has its own, a print by hand has none. The queue holds serialised PHP
     * objects, so the mark must be one that every released version writes and reads: a new property of
     * PrintOrderCommand, or a new stamp, cannot be decoded after a rollback, and the job would fail.
     */
    public function __invoke(PrintOrderCommand $command, ?DeduplicateStamp $deduplicateStamp = null): void
    {
        $queuedAsOpen = PrintOpenOrdersHandler::deduplicationKey($command->orderNumber) === (string) $deduplicateStamp?->getKey();
        $queuedByPoll = $queuedAsOpen || null !== $command->reprintRequestedAt;

        try {
            $order = $this->orderRepository->getByOrderNumber(
                $command->orderNumber,
                $command->reprintRequestedAt,
                $queuedByPoll ? self::queuedFor($deduplicateStamp) : null,
            );
        } catch (OrderNotFound $e) {
            // Retrying cannot make the order appear; fail immediately.
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        }

        // The queue hands out the job of a killed worker again after an hour. Until then somebody may have
        // asked again and got the receipt. Only a print answers a request, not its age: a job that is still in
        // the queue prints. But a job is retried for about 30 minutes and the poll queues a request for 24
        // hours only, so after a printer outage of more than about a day the staff must press again.
        if (null !== $command->reprintRequestedAt && null === $order->printRequestedAt) {
            $this->logger->info('The print request of order {orderNumber} is no longer pending, nothing to do.', ['orderNumber' => $command->orderNumber]);

            return;
        }

        // Nothing about a waiting order is kept here, so nothing is lost: the poll queues it when it is due. The job
        // was queued for another order of this number, or before the print time was moved back. Only the request
        // that is made for this order prints it early; one the poll would still find makes it due anyway.
        if ($queuedByPoll && $order->isWaiting && (null === $command->reprintRequestedAt || $command->reprintRequestedAt !== $order->printRequestedAt)) {
            $this->logger->info('Order {orderNumber} is not due yet, nothing to do.', ['orderNumber' => $command->orderNumber]);

            return;
        }

        // The order may have been cancelled or moved on while its job waited for the printer. Then only a
        // pending request still asks for the receipt; this job may be the last one that can answer it,
        // because the poll forgets a request after 24 hours.
        $isClosed = $queuedAsOpen && !$order->isNew;
        if ($isClosed && null === $order->printRequestedAt) {
            $this->logger->info('Order {orderNumber} is no longer open, nothing to do.', ['orderNumber' => $command->orderNumber]);

            return;
        }
        $onlyForRequest = $isClosed || null !== $command->reprintRequestedAt;

        // Every print answers a pending request, not only the job the request queued: the first print of
        // an open order takes the lock too. Otherwise the order is no longer open but its request still
        // looks pending until a newer print time is stored, and a poll in that gap would print it again.
        // The lock belongs to the request that is pending now, also when the job was queued by an older one:
        // one receipt answers both.
        $requestedAt = $order->printRequestedAt;
        $reprintLock = null;
        if (null !== $requestedAt && null !== $this->lockFactory) {
            $reprintLock = $this->lockFactory->createLock(
                'reprinted-'.md5($command->orderNumber.$requestedAt),
                self::PRINTING_LOCK_TTL,
                autoRelease: false,
            );
            try {
                $acquired = $reprintLock->acquire();
            } catch (LockException $e) {
                // A job that only answers the request is retried. Any other print does not depend on the lock.
                if ($onlyForRequest) {
                    throw $e;
                }
                $this->warnAboutLock($command, 'Order {orderNumber}: locking its print request failed, it may print twice: {error}', $e);
                $acquired = false;
            }
            if (!$acquired) {
                // Only the request itself is done. An open order (reopened) or one printed by hand
                // still has to come out.
                if ($onlyForRequest) {
                    $this->logger->info('Reprint of order {orderNumber} already done or being printed.', ['orderNumber' => $command->orderNumber]);

                    return;
                }
                $reprintLock = null;
            }
        }

        try {
            // Throws when the printer is unreachable or the connection breaks midway: the message is retried
            // by Messenger and the order stays "open" in Shopware, because the processor marks it only after
            // printing.
            $printed = ($this->printOrderProcessor)($order, $command->markInProgress);
        } catch (\Throwable $e) {
            // no whole receipt came out: the retry may print
            $this->release($reprintLock);

            // Retried all the same, only the log is quiet. By hand somebody waits for the receipt.
            if ($e instanceof PrinterUnreachable && $queuedAsOpen && $order->canWaitForPrinter($this->clock->now())) {
                throw new ReceiptCanWait($e);
            }

            throw $e;
        }

        // a dry run answers no request
        $printed ? $this->keepLocked($reprintLock, $command) : $this->release($reprintLock);

        // Monitoring counts these lines to notice an evening without a single receipt.
        $this->logger->notice('Order {orderNumber} printed.', [
            'orderNumber' => $command->orderNumber,
            'reprint' => $onlyForRequest,
        ]);
    }

    /**
     * Seconds since the poll queued the job, from the end of the lock it took then. Retries keep the stamp, and
     * every released version writes it.
     */
    private static function queuedFor(?DeduplicateStamp $stamp): float
    {
        return ($stamp?->getTtl() ?? 0.0) - ($stamp?->getKey()->getRemainingLifetime() ?? 0.0);
    }

    /**
     * The receipt is out: the request is done for as long as a poll may still find it. Never throws,
     * because a retry would print again for certain; without the lock that is only possible.
     */
    private function keepLocked(?LockInterface $lock, PrintOrderCommand $command): void
    {
        if (null === $lock) {
            return;
        }

        try {
            $held = $lock->isAcquired();
            // also takes back an expired lock, and throws when another process holds it by now
            $lock->refresh(self::REPRINT_LOCK_TTL);
            if (!$held) {
                $this->warnAboutLock($command, 'Order {orderNumber}: printing took longer than its request was locked, it may print twice.');
            }
        } catch (\Throwable $e) {
            $this->warnAboutLock($command, 'Order {orderNumber} printed, but its request could not be kept locked, it may print twice: {error}', $e);
        }
    }

    private function release(?LockInterface $lock): void
    {
        try {
            $lock?->release();
        } catch (LockException) {
            // it expires on its own; what made the print fail matters more
        }
    }

    private function warnAboutLock(PrintOrderCommand $command, string $message, ?\Throwable $e = null): void
    {
        $context = ['orderNumber' => $command->orderNumber];
        if (null !== $e) {
            $e = $e->getPrevious() ?? $e;
            // "someone else holds the lock" comes without a message
            $context['error'] = $e->getMessage() ?: $e::class;
        }
        $this->logger->warning($message, $context);
    }
}
