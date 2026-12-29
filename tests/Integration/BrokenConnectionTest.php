<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Veliu\OrderPrinter\Domain\Command\PrintOpenOrdersCommand;
use Veliu\OrderPrinter\Infra\EscPos\PrintConnectorFactory;
use Veliu\OrderPrinter\Infra\Shopware\Api\Client;
use Veliu\OrderPrinter\Infra\Symfony\Messenger\PrintOrderFailedListener;
use Veliu\OrderPrinter\Tests\Support\FakePrinter;
use Veliu\OrderPrinter\Tests\Support\FakeShopware;
use Veliu\OrderPrinter\Tests\Support\SpyLogger;

/**
 * The connection breaks while a receipt is sent: the job is retried, whatever queued it, and nothing else prints
 * twice. The printer is another process behind a real socket, and the connector waits as long as in production.
 */
final class BrokenConnectionTest extends KernelTestCase
{
    private const string RECEIPT_DIR = __DIR__.'/../../var/tests/receipts/';
    private const string REQUEST = 'shopbite_print_requested_at';

    private FakeShopware $shopware;
    private MockClock $clock;
    private SpyLogger $logger;
    private InMemoryTransport $queue;
    private ?FakePrinter $printer = null;
    private ?string $originalPrinterDsn = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->originalPrinterDsn = $_SERVER['PRINTER_DSN'] ?? null;
        $this->shopware = new FakeShopware();
        $this->clock = new MockClock('2027-01-02 12:00:00', 'UTC');
        $this->logger = new SpyLogger();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->printer?->stop();
        array_map('unlink', glob(self::RECEIPT_DIR.'*') ?: []);
        if (null === $this->originalPrinterDsn) {
            unset($_SERVER['PRINTER_DSN'], $_ENV['PRINTER_DSN']);
        } else {
            $_SERVER['PRINTER_DSN'] = $_ENV['PRINTER_DSN'] = $this->originalPrinterDsn;
        }
        parent::tearDown();
    }

    #[DataProvider('breaks')]
    public function testATornReceiptComesAgainAndTheOthersDoNot(string $break): void
    {
        $this->start(['healthy', $break, 'healthy']);
        array_map($this->shopware->add(...), ['10001', '10002', '10003']);

        $this->poll();
        $this->work();

        self::assertSame(['10001', 'torn', '10003'], $this->printer->receipts());
        self::assertSame(['in_progress', 'open', 'in_progress'], array_map($this->shopware->state(...), ['10001', '10002', '10003']));
        self::assertNull($this->shopware->field('10002', 'shopbite_printed_at'));
        self::assertSame(['10002'], $this->failedAttempts());

        $this->tick(5);

        self::assertSame(['10002'], $this->printer->receipts(), 'one whole receipt, and none again for the others');
        self::assertSame('in_progress', $this->shopware->state('10002'));
        self::assertCount(1, $this->failedAttempts());
    }

    /** @return iterable<string, array{string}> */
    public static function breaks(): iterable
    {
        yield 'midway' => ['breaks'];
        yield 'before the first byte, like a gateway whose printer is off' => ['hangs up at once'];
    }

    public function testATornReprintKeepsItsRequest(): void
    {
        $this->start(['breaks', 'healthy']);
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T11:59:00.000+00:00', 'shopbite_printed_at' => '2027-01-02T10:00:00.000+00:00']);
        $this->shopware->setState('10001', 'in_progress');

        $this->tick(5);

        self::assertSame(['torn', '10001'], $this->printer->receipts());
        self::assertSame(['10001'], $this->failedAttempts());
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('commands')]
    public function testATornReceiptOfACommandComesAgain(array $input, string $state): void
    {
        $this->start(['breaks', 'healthy']);
        $this->shopware->add('10001');
        $this->shopware->setState('10001', $state);

        new CommandTester(new Application(self::$kernel)->find('app:print-order'))->execute($input);
        $this->work();
        self::assertSame(['torn'], $this->printer->receipts());
        self::assertSame($state, $this->shopware->state('10001'));

        $this->clock->sleep(10);
        $this->work();
        $this->tick(3);

        self::assertSame(['10001'], $this->printer->receipts());
        self::assertSame(['10001'], $this->failedAttempts());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function commands(): iterable
    {
        yield 'all open' => [['--all-open' => true], 'open'];
        yield 'by hand' => [['--order-number' => '10001'], 'open'];
        yield 'by hand, printed before' => [['--order-number' => '10001'], 'in_progress'];
    }

    #[DataProvider('healthyPrinters')]
    public function testAHealthyPrinterPrintsEveryOrderOnce(string $behaviour): void
    {
        $this->start([$behaviour]);
        array_map($this->shopware->add(...), ['10001', '10002']);

        $this->tick(5);

        self::assertSame(['10001', '10002'], $this->printer->receipts());
        self::assertSame([], $this->failedAttempts());
    }

    /** @return iterable<string, array{string}> */
    public static function healthyPrinters(): iterable
    {
        yield 'reads until the end' => ['healthy'];
        yield 'slow' => ['slow'];
        yield 'closes right after the last byte' => ['closes after the cut'];
        yield 'resets the connection right after the last byte' => ['resets after the cut'];
        yield 'sends bytes back' => ['answers'];
        yield 'never closes and never answers' => ['never closes'];
    }

    /** @param list<string> $behaviours */
    private function start(array $behaviours): void
    {
        $this->printer = new FakePrinter($behaviours);
        $_SERVER['PRINTER_DSN'] = $_ENV['PRINTER_DSN'] = $this->printer->dsn;
        self::bootKernel();
        $container = static::getContainer();
        $container->set('clock', $this->clock);
        $container->set('logger', $this->logger);
        $container->set(Client::class, $this->shopware);
        $container->set(PrintConnectorFactory::class, new PrintConnectorFactory());
        $container->get(Connection::class)->executeStatement('DROP TABLE IF EXISTS lock_keys');
        $this->queue = $container->get('messenger.transport.async');
    }

    /** A poll and the work that is due, as many times as asked, 10 seconds apart. */
    private function tick(int $times): void
    {
        for ($i = 0; $i < $times; ++$i) {
            $this->clock->sleep(10);
            $this->poll();
            $this->work();
        }
    }

    private function poll(): void
    {
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOpenOrdersCommand(true));
    }

    /** Runs the print worker with the listeners of messenger:consume until nothing is due in the queue. */
    private function work(): void
    {
        $container = static::getContainer();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($container->get('messenger.retry.send_failed_message_for_retry_listener'));
        $dispatcher->addSubscriber($container->get('messenger.failure.release_deduplication_lock_on_failure_listener'));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, $container->get(PrintOrderFailedListener::class));
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });
        new Worker(['async' => $this->queue], $container->get(MessageBusInterface::class), $dispatcher, null, null, $this->clock)->run(['sleep' => 0]);
    }

    /** @return list<string> the order number of every attempt that failed */
    private function failedAttempts(): array
    {
        return array_values(array_map(
            static fn (array $record) => $record['context']['orderNumber'],
            array_filter($this->logger->recordsOfLevel('warning'), static fn (array $record) => str_contains($record['message'], 'will retry')),
        ));
    }
}
