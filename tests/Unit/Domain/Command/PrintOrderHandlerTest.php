<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Domain\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\DeduplicateStamp;
use Veliu\OrderPrinter\Domain\Address\Address;
use Veliu\OrderPrinter\Domain\Command\PrintOrderCommand;
use Veliu\OrderPrinter\Domain\Command\PrintOrderHandler;
use Veliu\OrderPrinter\Domain\Order\Exception\OrderNotFound;
use Veliu\OrderPrinter\Domain\Order\Exception\ReceiptCanWait;
use Veliu\OrderPrinter\Domain\Order\Order;
use Veliu\OrderPrinter\Domain\Order\OrderRepositoryInterface;
use Veliu\OrderPrinter\Domain\Service\PrinterUnreachable;
use Veliu\OrderPrinter\Domain\Service\PrintOrderProcessorInterface;
use Veliu\OrderPrinter\Tests\Support\FailingLockStore;
use Veliu\OrderPrinter\Tests\Support\SpyLogger;

#[CoversClass(PrintOrderHandler::class)]
final class PrintOrderHandlerTest extends TestCase
{
    private OrderRepositoryInterface&MockObject $orderRepository;
    private PrintOrderProcessorInterface&MockObject $printOrderProcessor;
    private SpyLogger $logger;
    private PrintOrderHandler $handler;

    #[\Override]
    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->printOrderProcessor = $this->createMock(PrintOrderProcessorInterface::class);

        $this->logger = new SpyLogger();
        $this->handler = new PrintOrderHandler($this->orderRepository, $this->printOrderProcessor, $this->logger);
    }

    public function testPrintsTheOrder(): void
    {
        $order = $this->createOrder('ORDER-123');
        $this->orderRepository->expects($this->once())->method('getByOrderNumber')->with('ORDER-123')->willReturn($order);
        $this->printOrderProcessor->expects($this->once())->method('__invoke')->with($order, true);

        ($this->handler)(new PrintOrderCommand('ORDER-123', true));

        self::assertSame([['level' => 'notice', 'message' => 'Order {orderNumber} printed.', 'context' => ['orderNumber' => 'ORDER-123', 'reprint' => false]]], $this->logger->records);
    }

    public function testAReprintRequestPrintsOnlyOnce(): void
    {
        $handler = new PrintOrderHandler($this->orderRepository, $this->printOrderProcessor, $this->logger, new LockFactory(new InMemoryStore()));
        $this->orderRepository->method('getByOrderNumber')->willReturn(
            $this->createOrder('ORDER-123', '2026-10-11T12:00:00.000Z'),
            $this->createOrder('ORDER-123', '2026-10-11T12:00:00.000Z'),
            $this->createOrder('ORDER-123', '2026-10-11T12:05:00.000Z'),
        );
        $this->printOrderProcessor->expects($this->exactly(2))->method('__invoke')->willReturnCallback(static fn () => true);

        $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));
        // same request again (e.g. storing the print time failed): no second receipt
        $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));
        // a new request prints again
        $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:05:00.000Z'));

        self::assertSame('Reprint of order {orderNumber} already done or being printed.', $this->logger->records[1]['message']);
    }

    /** The worker was killed, somebody asked again and got the receipt, then the queue hands out the old job. */
    public function testARequestAnsweredInTheMeantimeIsDropped(): void
    {
        $this->orderRepository->method('getByOrderNumber')->willReturn($this->createOrder('ORDER-123'));
        $this->printOrderProcessor->expects($this->never())->method('__invoke');

        ($this->handler)(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));

        self::assertSame([['level' => 'info', 'message' => 'The print request of order {orderNumber} is no longer pending, nothing to do.', 'context' => ['orderNumber' => 'ORDER-123']]], $this->logger->records);
    }

    /** The deduplication key tells a job of the poll from a print by hand and from a request. */
    #[DataProvider('jobsOfAClosedOrder')]
    public function testAClosedOrderPrintsUnlessThePollQueuedItWhileItWasOpen(?DeduplicateStamp $stamp, bool $prints): void
    {
        $this->orderRepository->method('getByOrderNumber')->willReturn($this->createOrder('ORDER-123', isNew: false));
        $this->printOrderProcessor->expects($this->exactly($prints ? 1 : 0))->method('__invoke')->willReturn(true);

        ($this->handler)(new PrintOrderCommand('ORDER-123', true), $stamp);

        self::assertSame([$prints
            ? ['level' => 'notice', 'message' => 'Order {orderNumber} printed.', 'context' => ['orderNumber' => 'ORDER-123', 'reprint' => false]]
            : ['level' => 'info', 'message' => 'Order {orderNumber} is no longer open, nothing to do.', 'context' => ['orderNumber' => 'ORDER-123']],
        ], $this->logger->records);
    }

    /** @return iterable<string, array{DeduplicateStamp|null, bool}> */
    public static function jobsOfAClosedOrder(): iterable
    {
        yield 'poll' => [new DeduplicateStamp('print-order-ORDER-123'), false];
        yield 'by hand' => [null, true];
        // nobody writes these, so nobody can say what they stand for: better a receipt too many
        yield 'key of another order' => [new DeduplicateStamp('print-order-ORDER-1234'), true];
        yield 'unknown key' => [new DeduplicateStamp('something-else'), true];
    }

    /** A job of the poll that answers the request of a closed order follows the rules of a request. */
    public function testThePollsJobOfAClosedOrderAnswersItsRequestOnce(): void
    {
        $store = new FailingLockStore();
        $handler = new PrintOrderHandler($this->orderRepository, $this->printOrderProcessor, $this->logger, new LockFactory($store));
        $this->orderRepository->method('getByOrderNumber')->willReturn($this->createOrder('ORDER-123', '2026-10-11T12:00:00.000Z', isNew: false));
        $this->printOrderProcessor->expects($this->once())->method('__invoke')->willReturn(true);
        $job = [new PrintOrderCommand('ORDER-123', true), new DeduplicateStamp('print-order-ORDER-123')];

        $store->broken = true;
        try {
            $handler(...$job);
            self::fail('expected the failure of the lock store');
        } catch (LockAcquiringException) {
        }
        $store->broken = false;
        $handler(...$job);
        $handler(...$job);

        self::assertTrue($this->logger->records[0]['context']['reprint']);
        self::assertSame('Reprint of order {orderNumber} already done or being printed.', $this->logger->records[1]['message']);
    }

    public function testAFailedReprintMayBeRetried(): void
    {
        $handler = new PrintOrderHandler($this->orderRepository, $this->printOrderProcessor, $this->logger, new LockFactory(new InMemoryStore()));
        $this->orderRepository->method('getByOrderNumber')->willReturn($this->createOrder('ORDER-123', '2026-10-11T12:00:00.000Z'));
        $calls = 0;
        $this->printOrderProcessor->method('__invoke')->willReturnCallback(static function () use (&$calls) {
            if (1 === ++$calls) {
                throw new \RuntimeException('Cannot connect to printer');
            }

            return true;
        });

        try {
            $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));
        } catch (\RuntimeException) {
        }
        $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));

        self::assertSame(2, $calls);
    }

    /** Ten minutes while it prints, so a killed process does not block the request for long; 25 hours once it is out. */
    public function testTheRequestIsLockedShortlyWhilePrintingAndLongAfterwards(): void
    {
        $store = new FailingLockStore();
        $handler = $this->handlerWith($store);
        $whilePrinting = [];
        $this->printOrderProcessor->method('__invoke')->willReturnCallback(static function () use ($store, &$whilePrinting) {
            $whilePrinting = $store->lifetimes;

            return true;
        });

        $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));

        self::assertSame([600.0], $whilePrinting);
        self::assertSame([600.0, 90000.0], $store->lifetimes);
    }

    public function testRequestsOfTwoOrdersAtTheSameMomentBothPrint(): void
    {
        $handler = $this->handlerWith(new FailingLockStore());
        $this->printOrderProcessor->expects($this->exactly(2))->method('__invoke')->willReturnCallback(static fn () => true);

        $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));
        $handler(new PrintOrderCommand('ORDER-124', true, '2026-10-11T12:00:00.000Z'));
    }

    /** One receipt too many is better than none: the print is not undone, and nothing is retried. */
    public function testAfterThePrintAFailingLockIsOnlyLogged(): void
    {
        $store = new FailingLockStore();
        $handler = $this->handlerWith($store);
        $this->printOrderProcessor->method('__invoke')->willReturnCallback(static function () use ($store) {
            return $store->broken = true;
        });

        $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));

        self::assertCount(1, $this->logger->recordsOfLevel('warning'));
        self::assertSame('ORDER-123', $this->logger->recordsOfLevel('warning')[0]['context']['orderNumber']);
        self::assertCount(1, $this->logger->recordsOfLevel('notice'), 'printed');
    }

    public function testTheRequestsOwnJobIsRetriedWhenItCannotBeLocked(): void
    {
        $store = new FailingLockStore();
        $store->broken = true;
        $handler = $this->handlerWith($store);
        $this->printOrderProcessor->expects($this->once())->method('__invoke')->willReturnCallback(static fn () => true);
        $command = new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z');

        try {
            $handler($command);
            self::fail('expected the failure of the lock store');
        } catch (LockAcquiringException) {
        }
        $store->broken = false;
        $handler($command);
    }

    public function testAnOpenOrderPrintsEvenWhenItsRequestCannotBeLocked(): void
    {
        $store = new FailingLockStore();
        $store->broken = true;
        $handler = $this->handlerWith($store);
        $this->printOrderProcessor->expects($this->once())->method('__invoke')->willReturnCallback(static fn () => true);

        $handler(new PrintOrderCommand('ORDER-123', true));

        self::assertCount(1, $this->logger->recordsOfLevel('warning'));
        self::assertCount(1, $this->logger->recordsOfLevel('notice'), 'printed');
    }

    public function testAFailingReleaseDoesNotHideThePrinterFailure(): void
    {
        $store = new FailingLockStore();
        $handler = $this->handlerWith($store);
        $this->printOrderProcessor->method('__invoke')->willReturnCallback(static function () use ($store): never {
            $store->broken = true;
            throw new \RuntimeException('Cannot connect to printer');
        });

        $this->expectExceptionMessage('Cannot connect to printer');
        $handler(new PrintOrderCommand('ORDER-123', true, '2026-10-11T12:00:00.000Z'));
    }

    private function handlerWith(FailingLockStore $store, string $printRequestedAt = '2026-10-11T12:00:00.000Z'): PrintOrderHandler
    {
        $this->orderRepository->method('getByOrderNumber')->willReturn($this->createOrder('ORDER-123', $printRequestedAt));

        return new PrintOrderHandler($this->orderRepository, $this->printOrderProcessor, $this->logger, new LockFactory($store));
    }

    public function testPropagatesPrinterFailuresSoMessengerRetries(): void
    {
        $order = $this->createOrder('ORDER-123');
        $this->orderRepository->method('getByOrderNumber')->willReturn($order);
        $this->printOrderProcessor->method('__invoke')->willThrowException($failure = new \RuntimeException('Cannot connect to printer'));

        try {
            ($this->handler)(new PrintOrderCommand('ORDER-123', true));
            self::fail('expected the printer failure');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame([], $this->logger->records, 'a failed print must not count as printed');
    }

    /** The order is for 18:30 on a later day and its receipt has been due since 06:00. */
    #[DataProvider('failures')]
    public function testOnlyAPrinterThatIsOffLetsTheReceiptWait(\Throwable $failure, string $now, ?DeduplicateStamp $stamp, bool $waits): void
    {
        $handler = new PrintOrderHandler($this->orderRepository, $this->printOrderProcessor, $this->logger, clock: new MockClock($now));
        $this->orderRepository->method('getByOrderNumber')->willReturn($this->createOrder(
            'ORDER-123',
            printAt: new \DateTimeImmutable('2027-01-09T06:00:00+01:00'),
            wishedAt: new \DateTimeImmutable('2027-01-09T18:30:00+01:00'),
        ));
        $this->printOrderProcessor->expects($this->once())->method('__invoke')->willThrowException($failure);

        try {
            $handler(new PrintOrderCommand('ORDER-123', true), $stamp);
            self::fail('Messenger retries only what fails');
        } catch (\Throwable $e) {
            self::assertSame($waits, $e instanceof ReceiptCanWait);
            self::assertSame($failure, $waits ? $e->getPrevious() : $e);
            self::assertSame($failure->getMessage(), $e->getMessage());
        }
    }

    /** @return iterable<string, array{\Throwable, string, DeduplicateStamp|null, bool}> */
    public static function failures(): iterable
    {
        $poll = new DeduplicateStamp('print-order-ORDER-123');
        yield 'printer off in the morning' => [new PrinterUnreachable('off'), '2027-01-09T06:30:00+01:00', $poll, true];
        yield 'last quiet second' => [new PrinterUnreachable('off'), '2027-01-09T14:44:59+01:00', $poll, true];
        yield '3:45 h before the wished time' => [new PrinterUnreachable('off'), '2027-01-09T14:45:00+01:00', $poll, false];
        yield 'by hand' => [new PrinterUnreachable('off'), '2027-01-09T06:30:00+01:00', null, false];
        yield 'paper out' => [new \RuntimeException('fwrite(): send of 512 bytes failed'), '2027-01-09T06:30:00+01:00', $poll, false];
    }

    public function testUnknownOrderIsNotRetried(): void
    {
        $this->orderRepository->method('getByOrderNumber')->willThrowException(new OrderNotFound('MISSING'));
        $this->printOrderProcessor->expects($this->never())->method('__invoke');

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $this->expectExceptionMessage('Order "MISSING" not found');

        ($this->handler)(new PrintOrderCommand('MISSING', true));
    }

    private function createOrder(string $number, ?string $printRequestedAt = null, bool $isNew = true, ?\DateTimeImmutable $printAt = null, ?\DateTimeImmutable $wishedAt = null): Order
    {
        return new Order(
            'some-identifier',
            $number,
            null,
            '0.00',
            '0.00',
            new Address('Dwight Schrute', 'Schrute Farm', 'Scranton', '123455656', null),
            [],
            $isNew,
            'Lieferung',
            new \DateTimeImmutable('2025-07-31'),
            false,
            wishedAt: $wishedAt,
            printRequestedAt: $printRequestedAt,
            printAt: $printAt,
        );
    }
}
