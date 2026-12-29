<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Order\Exception;

use Veliu\OrderPrinter\Domain\Service\PrinterUnreachable;

/**
 * The printer cannot be reached, and nobody needs the receipt yet (Order::canWaitForPrinter()). The job is retried
 * like every other one, only the log is quiet. Same text as the reason.
 */
final class ReceiptCanWait extends \RuntimeException
{
    public function __construct(PrinterUnreachable $reason)
    {
        parent::__construct($reason->getMessage(), 0, $reason);
    }

    /** Whether this made the job fail; Messenger wraps what a handler throws. */
    public static function isReasonOf(?\Throwable $e): bool
    {
        for (; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof self) {
                return true;
            }
        }

        return false;
    }
}
