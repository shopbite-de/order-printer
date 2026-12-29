<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\Symfony\Messenger;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Veliu\OrderPrinter\Domain\Order\Exception\ReceiptCanWait;

/**
 * The logger of Messenger's retry listener (Kernel::process()). It logs every job it gives up as critical, next to
 * the line of PrintOrderFailedListener. While the receipt can wait for the printer, that is only an info.
 *
 * @psalm-api
 */
final class WaitingReceiptLogger extends AbstractLogger
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;
        if (LogLevel::CRITICAL === $level && $exception instanceof \Throwable && ReceiptCanWait::isReasonOf($exception)) {
            $level = LogLevel::INFO;
        }

        $this->logger->log($level, $message, $context);
    }
}
