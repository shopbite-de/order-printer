<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Unit\Infra\Symfony\Messenger;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Veliu\OrderPrinter\Domain\Command\PrintOpenOrdersCommand;
use Veliu\OrderPrinter\Domain\Order\Exception\ReceiptCanWait;
use Veliu\OrderPrinter\Domain\Service\PrinterUnreachable;
use Veliu\OrderPrinter\Infra\Symfony\Messenger\WaitingReceiptLogger;
use Veliu\OrderPrinter\Tests\Support\SpyLogger;

#[CoversClass(WaitingReceiptLogger::class)]
final class WaitingReceiptLoggerTest extends TestCase
{
    #[DataProvider('records')]
    public function testOnlyAReceiptThatCanWaitIsQuiet(string $level, array $context, string $expected): void
    {
        $spy = new SpyLogger();

        new WaitingReceiptLogger($spy)->log($level, 'text {class}', $context);

        self::assertSame([['level' => $expected, 'message' => 'text {class}', 'context' => $context]], $spy->records);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function records(): iterable
    {
        $failed = static fn (\Throwable $e) => ['class' => 'x', 'exception' => new HandlerFailedException(new Envelope(new PrintOpenOrdersCommand(true)), [$e])];
        yield 'can wait' => ['critical', $failed(new ReceiptCanWait(new PrinterUnreachable('off'))), 'info'];
        yield 'can wait, will be retried' => ['warning', $failed(new ReceiptCanWait(new PrinterUnreachable('off'))), 'warning'];
        yield 'printer off, receipt needed' => ['critical', $failed(new PrinterUnreachable('off')), 'critical'];
        yield 'another failure' => ['critical', $failed(new \RuntimeException('Shopware down')), 'critical'];
        yield 'no exception' => ['critical', ['class' => 'x'], 'critical'];
    }
}
