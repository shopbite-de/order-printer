<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Veliu\OrderPrinter\Domain\Api\RequestInterface;
use Veliu\OrderPrinter\Domain\Command\PrintOpenOrdersCommand;
use Veliu\OrderPrinter\Domain\Command\PrintOrderCommand;
use Veliu\OrderPrinter\Infra\EscPos\PrintConnectorFactory;
use Veliu\OrderPrinter\Infra\Shopware\Api\Client;
use Veliu\OrderPrinter\Infra\Symfony\Messenger\PrintOrderFailedListener;
use Veliu\OrderPrinter\Tests\Support\FakePrinter;
use Veliu\OrderPrinter\Tests\Support\FakeShopware;
use Veliu\OrderPrinter\Tests\Support\SpyLogger;

/**
 * The receipt of an order for a later day is due at 06:00, hours before the kitchen switches its printer on. What
 * the log says until then: poll, queue, worker, listeners and connector are the real ones, Shopware is FakeShopware,
 * the clock is a mock and runs in steps of 30 seconds. The rule is Order::canWaitForPrinter().
 */
final class PrinterOffBeforeTheServiceTest extends KernelTestCase
{
    private const string RECEIPT_DIR = __DIR__.'/../../var/tests/receipts/';
    private const string NUMBER = '10001';
    private const string PRINT_AT = '2027-01-09T06:00:00+01:00';
    private const string WISHED_AT = '2027-01-09T18:30:00+01:00';
    private const string GAVE_UP = 'Printing order {orderNumber} failed permanently after {attempts} attempt(s): {error}';

    private FakeShopware $shopware;
    private MockClock $clock;
    private SpyLogger $logger;
    private InMemoryTransport $queue;
    private InMemoryTransport $failed;
    private string $printerAddress;
    /** @var resource|null */
    private $printer = null;
    private ?string $originalPrinterDsn = null;

    #[\Override]
    protected function setUp(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->printerAddress = 'tcp://'.stream_socket_get_name($socket, false);
        fclose($socket);
        $this->originalPrinterDsn = $_SERVER['PRINTER_DSN'] ?? null;
        $_SERVER['PRINTER_DSN'] = $_ENV['PRINTER_DSN'] = $this->printerAddress;

        self::bootKernel();
        $container = static::getContainer();
        $this->shopware = new FakeShopware();
        $this->clock = new MockClock(self::PRINT_AT);
        $this->logger = new SpyLogger();
        $container->set('clock', $this->clock);
        $container->set('logger', $this->logger);
        $container->set(Client::class, $this->shopware);
        $container->get(Connection::class)->executeStatement('DROP TABLE IF EXISTS lock_keys');
        $this->queue = $container->get('messenger.transport.async');
        $this->failed = $container->get('messenger.transport.failed');
        $this->cleanReceipts();
    }

    #[\Override]
    protected function tearDown(): void
    {
        null === $this->printer || fclose($this->printer);
        $this->cleanReceipts();
        if (null === $this->originalPrinterDsn) {
            unset($_SERVER['PRINTER_DSN'], $_ENV['PRINTER_DSN']);
        } else {
            $_SERVER['PRINTER_DSN'] = $_ENV['PRINTER_DSN'] = $this->originalPrinterDsn;
        }
        parent::tearDown();
    }

    /**
     * No error until 3:45 h before the wished time, and one at the latest 3 h before it. $limit is the lead time
     * (here 120 minutes) and 60 minutes before the wished time.
     */
    #[DataProvider('ordersForLater')]
    public function testIsQuietUntilTheReceiptMatters(string $printAt, string $wishedAt, string $quietUntil, string $limit): void
    {
        $this->clock->modify($printAt);
        $this->shopware->add(self::NUMBER, ['shopbite_print_at' => $printAt, 'shopbite_wished_at' => $wishedAt]);

        $this->runUntil($quietUntil);
        self::assertSame([], $this->errors(), 'quiet while the receipt is not needed');
        self::assertNotSame([], $this->waitingLines(), 'the log says what the order waits for');
        self::assertSame(self::NUMBER, $this->waitingLines()[0]['context']['orderNumber']);
        self::assertStringContainsString('Cannot connect to printer', $this->waitingLines()[0]['context']['error']);

        $this->runUntil($limit);
        self::assertContains(['error', self::GAVE_UP], $this->errors(), 'the alarm comes before the kitchen needs the receipt');
        self::assertSame('open', $this->shopware->state(self::NUMBER));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function ordersForLater(): iterable
    {
        yield 'evening' => [self::PRINT_AT, self::WISHED_AT, '2027-01-09T14:44:30+01:00', '2027-01-09T15:30:00+01:00'];
        yield 'lunch' => [self::PRINT_AT, '2027-01-09T12:00:00+01:00', '2027-01-09T08:14:30+01:00', '2027-01-09T09:00:00+01:00'];
        yield 'after midnight' => [self::PRINT_AT, '2027-01-10T00:30:00+01:00', '2027-01-09T20:44:30+01:00', '2027-01-09T21:30:00+01:00'];
        yield 'the day summer time begins' => ['2027-03-28T06:00:00+02:00', '2027-03-28T12:00:00+02:00', '2027-03-28T08:14:30+02:00', '2027-03-28T09:00:00+02:00'];
        yield 'in UTC, as Shopware returns a date field' => ['2027-01-09T05:00:00.000+00:00', '2027-01-09T17:30:00.000+00:00', '2027-01-09T14:44:30+01:00', '2027-01-09T15:30:00+01:00'];
    }

    /** @param array<string, string> $customFields */
    #[DataProvider('ordersThatMatterNow')]
    public function testLogsAsBeforeWhenTheReceiptIsNeeded(array $customFields, string $now = self::PRINT_AT): void
    {
        $this->clock->modify($now);
        $this->shopware->add(self::NUMBER, $customFields);

        $this->runFor(2100);

        self::assertSame(self::logOfAWindow(), $this->jobLog());
        $error = $this->logger->recordsOfLevel('error')[0];
        self::assertSame(self::NUMBER, $error['context']['orderNumber']);
        self::assertSame(11, $error['context']['attempts']);
        self::assertStringStartsWith('Handling "Veliu\OrderPrinter\Domain\Command\PrintOrderCommand" failed: Cannot connect to printer "'.$this->printerAddress.'": ', $error['context']['error']);
    }

    /** @return iterable<string, array{0: array<string, string>, 1?: string}> */
    public static function ordersThatMatterNow(): iterable
    {
        $later = ['shopbite_print_at' => self::PRINT_AT, 'shopbite_wished_at' => self::WISHED_AT];
        yield 'for today' => [[]];
        yield 'for today, in the evening' => [[], '2027-01-09T19:00:00+01:00'];
        yield 'for later, the kitchen starts soon' => [$later, '2027-01-09T14:20:00+01:00'];
        yield 'for later, the wished time has passed' => [$later, '2027-01-09T19:00:00+01:00'];
        yield 'for later, printed by "Jetzt drucken"' => [$later + ['shopbite_print_requested_at' => '2027-01-09T04:59:00.000+00:00']];
        yield 'for later, "Jetzt drucken" the day before' => [$later + ['shopbite_print_requested_at' => '2027-01-08T17:59:00.000+00:00'], '2027-01-08T19:00:00+01:00'];
        yield 'for early in the morning' => [['shopbite_print_at' => '2027-01-09T05:30:00+01:00', 'shopbite_wished_at' => '2027-01-09T07:00:00+01:00']];
        yield 'no wished time' => [['shopbite_print_at' => self::PRINT_AT]];
        yield 'unreadable wished time' => [['shopbite_wished_at' => 'quatsch'] + $later];
        yield 'no print time' => [['shopbite_wished_at' => self::WISHED_AT]];
    }

    public function testAPrintByHandLogsAsBefore(): void
    {
        $this->shopware->add(self::NUMBER, ['shopbite_print_at' => '2027-01-10T06:00:00+01:00', 'shopbite_wished_at' => '2027-01-10T18:30:00+01:00']);

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand(self::NUMBER, true));
        $this->runFor(2100);

        self::assertSame(self::logOfAWindow(), $this->jobLog());
    }

    /** The printer is off as well, but that is not why the job fails. */
    public function testAnotherFailureLogsAsBefore(): void
    {
        $this->shopware->add(self::NUMBER, ['shopbite_print_at' => self::PRINT_AT, 'shopbite_wished_at' => self::WISHED_AT]);
        $this->shopware->before = static function (RequestInterface $request): void {
            '/api/search/order-delivery' !== $request->getUri() || throw new \RuntimeException('Shopware down');
        };

        $this->runFor(2100);

        self::assertSame(self::logOfAWindow(), $this->jobLog());
    }

    /** The printer is on: a connection that breaks midway leaves a torn receipt, and somebody has to know. */
    public function testAConnectionThatBreaksLogsAsBefore(): void
    {
        $printer = new FakePrinter(['breaks'], $this->printerAddress);
        static::getContainer()->set(PrintConnectorFactory::class, new PrintConnectorFactory(patience: 0.2));
        $this->shopware->add(self::NUMBER, ['shopbite_print_at' => self::PRINT_AT, 'shopbite_wished_at' => self::WISHED_AT]);

        try {
            $this->runFor(2100);
        } finally {
            $printer->stop();
        }

        self::assertSame(self::logOfAWindow(), $this->jobLog());
        self::assertStringContainsString('The receipt was not sent completely to printer', $this->logger->recordsOfLevel('error')[0]['context']['error']);
        self::assertSame('open', $this->shopware->state(self::NUMBER));
    }

    /** Quiet or not, the same attempts at the same moments, the same failed jobs, and one receipt. */
    public function testPrintsAsAnOrderForToday(): void
    {
        $this->shopware->add('10001', ['shopbite_print_at' => self::PRINT_AT, 'shopbite_wished_at' => self::WISHED_AT]);
        $this->shopware->add('10002');
        $attempts = [];
        $this->shopware->before = function (RequestInterface $request) use (&$attempts): void {
            if ('/api/search/order-delivery' === $request->getUri()) {
                $attempts[$request->getBody()['filter'][0]['value']][] = $this->clock->now()->format('H:i:s');
            }
        };

        $this->runFor(3 * 3600);

        self::assertGreaterThan(50, \count($attempts['10001']));
        self::assertSame($attempts['10002'], $attempts['10001']);
        $failed = array_count_values(array_map(static fn ($envelope) => $envelope->getMessage()->orderNumber, $this->failed->getSent()));
        self::assertGreaterThan(3, $failed['10001']);
        self::assertSame($failed['10002'], $failed['10001']);
        self::assertSame('open', $this->shopware->state('10001'));
        self::assertSame([], glob(self::RECEIPT_DIR.'*'), 'no receipt copy');

        $this->printer = stream_socket_server($this->printerAddress);
        $this->runFor(3600);

        $printed = $this->printed();
        sort($printed);
        self::assertSame(['10001', '10002'], $printed);
        self::assertSame('in_progress', $this->shopware->state('10001'));
        self::assertSame([], $this->queue->get(10_000));
    }

    /** @return list<array{string, string}> level and text of a window of retries, as every release wrote them */
    private static function logOfAWindow(): array
    {
        $log = [];
        for ($retry = 0; $retry < 10; ++$retry) {
            $log[] = ['warning', 'Error thrown while handling message {class}. Sending for retry #{retryCount} using {delay} ms delay. Error: "{error}"'];
            $log[] = ['warning', 'Printing order {orderNumber} failed (attempt {attempts}), will retry: {error}'];
        }
        $log[] = ['critical', 'Error thrown while handling message {class}. Removing from transport after {retryCount} retries. Error: "{error}"'];
        $log[] = ['error', self::GAVE_UP];

        return $log;
    }

    /** @return list<array{string, string}> the lines about failed jobs, up to the first job that was given up */
    private function jobLog(): array
    {
        $lines = [];
        foreach ($this->logger->records as $record) {
            if (isset($record['context']['error'])) {
                $lines[] = [$record['level'], $record['message']];
                if (self::GAVE_UP === $record['message']) {
                    break;
                }
            }
        }

        return $lines;
    }

    /** @return list<array{string, string}> */
    private function errors(): array
    {
        return array_values(array_map(
            static fn (array $record) => [$record['level'], $record['message']],
            array_filter($this->logger->records, static fn (array $record) => \in_array($record['level'], ['error', 'critical', 'alert', 'emergency'], true)),
        ));
    }

    /** @return list<array{level: string, message: string, context: array}> */
    private function waitingLines(): array
    {
        return array_values(array_filter(
            $this->logger->recordsOfLevel('notice'),
            static fn (array $record) => str_contains($record['message'], 'waits for the printer'),
        ));
    }

    private function runFor(int $seconds): void
    {
        $this->runUntil($this->clock->now()->modify("+$seconds seconds")->format(\DATE_ATOM));
    }

    private function runUntil(string $end): void
    {
        $end = new \DateTimeImmutable($end);
        while ($this->clock->now() <= $end) {
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOpenOrdersCommand(true));
            $this->work();
            $this->clock->sleep(30);
            // the traces of a whole morning, of every query and exception, do not fit into the memory
            !self::$kernel->isDebug() || static::getContainer()->get('doctrine.debug_data_holder')->reset();
            foreach (array_keys($this->logger->records) as $key) {
                unset($this->logger->records[$key]['context']['exception']);
            }
        }
    }

    /** Runs the print worker with the listeners of messenger:consume until nothing is due in the queue. */
    private function work(): void
    {
        $container = static::getContainer();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($container->get('messenger.retry.send_failed_message_for_retry_listener'));
        $dispatcher->addSubscriber($container->get('messenger.failure.send_failed_message_to_failure_transport_listener'));
        $dispatcher->addSubscriber($container->get('messenger.failure.release_deduplication_lock_on_failure_listener'));
        $dispatcher->addListener(WorkerMessageFailedEvent::class, $container->get(PrintOrderFailedListener::class));
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });
        new Worker(['async' => $this->queue], $container->get(MessageBusInterface::class), $dispatcher, null, null, $this->clock)->run(['sleep' => 0]);
    }

    /** @return list<string> the order number of every receipt the printer got */
    private function printed(): array
    {
        $numbers = [];
        while ($connection = @stream_socket_accept($this->printer, 0)) {
            preg_match('/Bestellnummer: (\w+)/', (string) stream_get_contents($connection), $m);
            $numbers[] = $m[1] ?? 'unreadable receipt';
            fclose($connection);
        }

        return $numbers;
    }

    private function cleanReceipts(): void
    {
        is_dir(self::RECEIPT_DIR) || mkdir(self::RECEIPT_DIR, 0777, true);
        array_map('unlink', glob(self::RECEIPT_DIR.'*') ?: []);
    }
}
