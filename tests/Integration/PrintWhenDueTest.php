<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DeduplicateStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Veliu\OrderPrinter\Domain\Api\RequestInterface;
use Veliu\OrderPrinter\Domain\Command\PrintOpenOrdersCommand;
use Veliu\OrderPrinter\Domain\Command\PrintOrderCommand;
use Veliu\OrderPrinter\Domain\Command\PrintOrderHandler;
use Veliu\OrderPrinter\Domain\Service\PrintOrderProcessorInterface;
use Veliu\OrderPrinter\Infra\Shopware\Api\Client;
use Veliu\OrderPrinter\Infra\Shopware\OrderRepository;
use Veliu\OrderPrinter\Tests\Support\FakeShopware;
use Veliu\OrderPrinter\Tests\Support\SpyLogger;

/**
 * Walks the states and events of an order that is printed later (custom field shopbite_print_at): poll,
 * queue, worker and printer are the real ones, Shopware is FakeShopware, the clock is a mock.
 *
 * The second half walks a job that waited while its order moved on. "Closed" is every state but open:
 *
 * | Job of          | Order when the job runs            | Receipt                                              |
 * | --------------- | ---------------------------------- | ---------------------------------------------------- |
 * | poll            | open and due, also reopened        | yes                                                  |
 * | poll            | open, not due (any more)           | no, a later poll queues it when it is due            |
 * | poll            | closed, no pending request         | no                                                   |
 * | poll            | closed, pending request            | yes, unless a print of that request ran or runs      |
 * | request         | any, request pending               | yes, unless a print of that request ran or runs      |
 * | request         | any, request answered              | no                                                   |
 * | request         | another one that is not due        | no, a later poll queues it when it is due            |
 * | print by hand   | any                                | yes                                                  |
 *
 * Due is what is due for the poll. A request makes an order due for 24 hours, for a job counted back from the
 * moment it was queued: the request that queued it does not run out while the job waits for the printer.
 * When orders share the number, a job takes a due one before a closed one, and a print by hand takes the one
 * that is due first when all of them wait.
 *
 * Events: printer off and back, process killed before or after the receipt, two jobs of one order in
 * either order, a poll that overlaps a running job, a failing or lost answer to "in progress".
 */
final class PrintWhenDueTest extends KernelTestCase
{
    private const string RECEIPT_DIR = __DIR__.'/../../var/tests/receipts/';
    private const string FIELD = 'shopbite_print_at';
    private const string REQUEST = 'shopbite_print_requested_at';

    private FakeShopware $shopware;
    private MockClock $clock;
    private SpyLogger $logger;
    private InMemoryTransport $queue;
    /** @var resource|null */
    private $printer;
    private string $printerAddress;
    private ?string $originalPrinterDsn = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->originalPrinterDsn = $_SERVER['PRINTER_DSN'] ?? null;
        $this->shopware = new FakeShopware();
        $this->clock = new MockClock('2027-01-02 12:00:00', 'UTC');
        $this->logger = new SpyLogger();
        $this->printer = stream_socket_server('tcp://127.0.0.1:0');
        $this->printerAddress = 'tcp://'.stream_socket_get_name($this->printer, false);
        $this->startPrintService($this->printerAddress);
        // the locks live in the database of the service and survive a restart
        static::getContainer()->get(Connection::class)->executeStatement('DROP TABLE IF EXISTS lock_keys');
        $this->cleanReceipts();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->switchPrinterOff();
        $this->cleanReceipts();
        if (null === $this->originalPrinterDsn) {
            unset($_SERVER['PRINTER_DSN'], $_ENV['PRINTER_DSN']);
        } else {
            $_SERVER['PRINTER_DSN'] = $_ENV['PRINTER_DSN'] = $this->originalPrinterDsn;
        }
        parent::tearDown();
    }

    /** @param array<string, mixed>|null $customFields */
    #[DataProvider('printedAtOnce')]
    public function testPrintsAtOnceExactlyOnceWithoutAWarning(?array $customFields): void
    {
        $this->shopware->add('10001', $customFields);

        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
        self::assertSame([], $this->logger->recordsOfLevel('warning'));
    }

    /** @return iterable<string, array{array<string, mixed>|null}> */
    public static function printedAtOnce(): iterable
    {
        yield 'no custom fields' => [null];
        yield 'empty custom fields' => [[]];
        yield 'other custom fields' => [['acme' => ['a' => 1]]];
        yield 'null' => [[self::FIELD => null]];
        yield 'empty' => [[self::FIELD => '']];
        yield 'blank' => [[self::FIELD => '  ']];
        yield 'past' => [[self::FIELD => '2027-01-02T12:59:59+01:00']];
        yield 'this very moment' => [[self::FIELD => '2027-01-02T13:00:00+01:00']];
        yield 'long past' => [[self::FIELD => '2026-12-01T13:00:00+01:00']];
    }

    #[DataProvider('unreadable')]
    public function testUnreadablePrintTimePrintsAtOnceAndWarnsOnce(mixed $value): void
    {
        $this->shopware->add('10001', [self::FIELD => $value]);

        // several polls see the order before the worker gets to print it
        $this->poll();
        $this->poll();
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
        self::assertCount(1, $this->unreadableWarnings());
        self::assertSame('10001', $this->unreadableWarnings()[0]['context']['orderNumber']);
    }

    public function testARestartDoesNotRepeatTheWarning(): void
    {
        $this->shopware->add('10001', [self::FIELD => 'quatsch']);

        $this->poll();
        $this->startPrintService($this->printerAddress);
        $this->poll();

        self::assertCount(1, $this->unreadableWarnings());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadable(): iterable
    {
        yield 'words' => ['quatsch'];
        yield 'words PHP reads as a date' => ['tomorrow'];
        yield 'no offset' => ['2027-01-09T17:00:00'];
        yield 'a day that does not exist' => ['2027-02-30T17:00:00+01:00'];
        yield 'an hour that does not exist' => ['2027-01-09T25:00:00+01:00'];
        yield 'a number' => [1830000000];
        yield 'a list' => [['2027-01-09T17:00:00+01:00']];
        yield 'an offset that does not exist' => ['2027-01-09T17:00:00+99:99'];
    }

    #[DataProvider('dueMoments')]
    public function testWaitsUntilTheMomentAndThenPrintsExactlyOnce(string $printAt, string $lastPollBefore, string $firstPollAfter): void
    {
        $this->shopware->add('10001', [self::FIELD => $printAt]);

        $this->tick(2);
        $this->clock->modify($lastPollBefore);
        $this->tick();
        self::assertSame([], $this->printed());
        self::assertSame('open', $this->shopware->state('10001'));
        self::assertSame([], glob(self::RECEIPT_DIR.'*'), 'no receipt copy either');

        $this->clock->modify($firstPollAfter);
        $this->tick(3);
        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
        self::assertSame([], $this->logger->recordsOfLevel('warning'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function dueMoments(): iterable
    {
        yield 'offset of the shop' => ['2027-01-09T17:00:00+01:00', '2027-01-09 15:59:59', '2027-01-09 16:00:00'];
        yield 'UTC, as Shopware returns a date field' => ['2027-01-09T16:00:00.000+00:00', '2027-01-09 15:59:59', '2027-01-09 16:00:00'];
        yield 'Z' => ['2027-01-09T16:00:00Z', '2027-01-09 15:59:59', '2027-01-09 16:00:00'];
        yield 'before the change to summer time' => ['2027-03-28T01:30:00+01:00', '2027-03-28 00:29:59', '2027-03-28 00:30:00'];
        yield 'after the change to summer time' => ['2027-03-28T17:00:00+02:00', '2027-03-28 14:59:59', '2027-03-28 15:00:00'];
        yield 'first 02:30 when summer time ends' => ['2027-10-31T02:30:00+02:00', '2027-10-31 00:29:59', '2027-10-31 00:30:00'];
        yield 'second 02:30 when summer time ends' => ['2027-10-31T02:30:00+01:00', '2027-10-31 01:29:59', '2027-10-31 01:30:00'];
    }

    public function testPrintTimeMovedForwardOrRemovedPrintsWithTheNextPoll(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->shopware->add('10002', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->tick();
        self::assertSame([], $this->printed());

        $this->shopware->setField('10001', self::FIELD, '2027-01-02T12:30:00+01:00');
        $this->shopware->removeField('10002', self::FIELD);
        $this->tick(2);

        self::assertSame(['10001', '10002'], $this->printed());
    }

    public function testPrintTimeMovedBackWaitsForTheNewOne(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->tick();
        $this->shopware->setField('10001', self::FIELD, '2027-01-10T17:00:00+01:00');

        $this->clock->modify('2027-01-09 20:00:00');
        $this->tick();
        self::assertSame([], $this->printed());

        $this->clock->modify('2027-01-10 16:00:00');
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());
    }

    public function testRestartWhileWaitingAndServiceOffAtTheDueMoment(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->tick();
        $this->startPrintService($this->printerAddress);
        $this->tick();
        self::assertSame([], $this->printed());

        // off from the morning until three hours after the due moment
        $this->clock->modify('2027-01-09 19:00:00');
        $this->startPrintService($this->printerAddress);
        $this->tick(2);
        $this->startPrintService($this->printerAddress);
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    public function testPrinterOffAtTheDueMomentPrintsOnceWhenItIsBack(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-02T14:00:00+01:00']);
        $this->tick();
        $this->switchPrinterOff();

        $this->clock->modify('2027-01-02 13:00:00');
        $this->tick(2);
        self::assertSame('open', $this->shopware->state('10001'));

        $this->printer = stream_socket_server($this->printerAddress);
        $this->clock->sleep(60);
        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
    }

    public function testCancelledWhileItWaitsIsNeverPrinted(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->tick();
        $this->shopware->setState('10001', 'cancelled');

        $this->clock->modify('2027-01-09 16:00:00');
        $this->tick(2);

        self::assertSame([], $this->printed());
        self::assertSame('cancelled', $this->shopware->state('10001'));
    }

    public function testFailedPollIsMadeUpForByTheNextOne(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->tick();

        $this->clock->modify('2027-01-09 16:00:00');
        $this->shopware->before = static fn () => throw new \RuntimeException('Shopware down');
        $this->failingPoll();
        self::assertSame([], $this->printed());

        $this->shopware->before = null;
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());
    }

    public function testAFailingLaterPageDoesNotHoldBackTheOrdersBeforeIt(): void
    {
        $this->shopware->add('10001');
        $this->addWaitingOrders(60);
        $this->shopware->add('10002');

        $searches = 0;
        $this->shopware->before = static function (RequestInterface $request) use (&$searches): void {
            if ('/api/search/order' === $request->getUri() && 2 === ++$searches) {
                throw new \RuntimeException('Shopware down');
            }
        };
        $this->failingPoll();
        self::assertSame(['10001'], $this->queued());

        $this->shopware->before = null;
        $this->tick(2);
        self::assertSame(['10001', '10002'], $this->printed());
    }

    public function testOverlappingPollsQueueADueOrderOnce(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-02T13:00:00+01:00']);
        $this->shopware->add('10002', [self::FIELD => '2027-01-09T17:00:00+01:00']);

        // the second poll starts while the first one waits for the answer of Shopware
        $inner = false;
        $this->shopware->before = function () use (&$inner): void {
            if (!$inner) {
                $inner = true;
                $this->poll();
            }
        };
        $this->poll();
        $this->shopware->before = null;

        self::assertSame(['10001'], $this->queued());
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());
    }

    /** Shopware returns at most 500 orders for one search. */
    public function testMoreWaitingOrdersThanAPageDoNotHideADueOne(): void
    {
        $this->addWaitingOrders(520);
        $this->shopware->add('10001');
        $this->shopware->add('10002', [self::FIELD => '2027-01-02T12:00:00+01:00']);

        $this->poll();
        self::assertSame(['10001', '10002'], $this->queued());
        $this->tick(2);

        self::assertSame(['10001', '10002'], $this->printed());
    }

    /** The orders leave the state "open" while the pages are read; none may be skipped by that. */
    public function testOrdersLeavingTheSearchWhileThePagesAreRead(): void
    {
        for ($i = 0; $i < 120; ++$i) {
            $this->shopware->add($numbers[] = (string) (10000 + $i));
        }
        $this->shopware->before = function (RequestInterface $request) use ($numbers): void {
            if ('/api/search/order' === $request->getUri()) {
                foreach (\array_slice($this->queued(), 0, 40) as $number) {
                    $this->shopware->setState($number, 'in_progress');
                }
            }
        };

        $this->poll();

        self::assertSame($numbers, $this->queued());
    }

    /** "Jetzt drucken" in the backoffice prints a waiting order early, and it is done then. */
    public function testPrintRequestForAWaitingOrder(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-02T14:00:00+01:00']);
        $this->tick();
        self::assertSame([], $this->printed());
        $this->shopware->setField('10001', self::REQUEST, '2027-01-02T12:00:00.000Z');
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));

        $this->clock->modify('2027-01-02 13:00:00');
        $this->tick(2);
        self::assertSame([], $this->printed(), 'not a second time at the due moment');
    }

    /** The request arrives between the two searches of a poll: only one of the two paths may print it. */
    public function testPrintRequestDuringAPollPrintsOnce(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-02T14:00:00+01:00']);
        $searches = 0;
        $this->shopware->before = function (RequestInterface $request) use (&$searches): void {
            if ('/api/search/order' === $request->getUri() && 2 === ++$searches) {
                $this->shopware->setField('10001', self::REQUEST, '2027-01-02T12:00:00.000Z');
            }
        };

        $this->poll();
        $this->poll();

        self::assertSame(['10001'], $this->queued());
    }

    /**
     * After the early print the order is no longer open, but its request looks pending until a newer
     * print time is stored. No poll in that gap may print it a second time.
     */
    #[DataProvider('requestStaysPending')]
    public function testPrintRequestForAnOpenOrderPrintsOnceWhileItLooksPending(?string $printAt, string $gap): void
    {
        $this->shopware->add('10001', [self::FIELD => $printAt, self::REQUEST => 'clock behind' === $gap ? '2027-01-02T12:00:30.000Z' : '2027-01-02T12:00:00.000Z']);
        $this->openGap($gap);

        $this->tick(5);

        self::assertSame(['10001'], $this->printed());
        self::assertSame([false], $this->reprintFlags(), 'the first receipt is no reprint');
        self::assertSame('in_progress', $this->shopware->state('10001'));
    }

    /** @return iterable<string, array{string|null, string}> */
    public static function requestStaysPending(): iterable
    {
        foreach (['waiting order' => '2027-01-09T17:00:00+01:00', 'order for today' => null] as $order => $printAt) {
            yield $order.', storing the print time fails' => [$printAt, 'storing fails'];
            yield $order.', poll before the print time is stored' => [$printAt, 'poll in between'];
            yield $order.', clock of the printer 30 s behind' => [$printAt, 'clock behind'];
        }
    }

    public function testRequestThatArrivesWhileTheJobIsQueuedPrintsOnce(): void
    {
        $this->shopware->add('10001');
        $this->poll();
        $this->shopware->setField('10001', self::REQUEST, '2027-01-02T12:00:00.000Z');
        $this->openGap('storing fails');
        $this->work();
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    public function testALaterRequestPrintsAgain(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00', self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->openGap('storing fails');
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());

        $this->shopware->setField('10001', self::REQUEST, '2027-01-02T12:05:00.000Z');
        $this->clock->modify('2027-01-02 12:05:00');
        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        self::assertSame([false, true], $this->reprintFlags());
    }

    public function testRequestedPrintIsRetriedAfterAFailure(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00', self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->openGap('storing fails');
        $this->switchPrinterOff();
        $this->tick(3);
        self::assertSame('open', $this->shopware->state('10001'));

        $this->printer = stream_socket_server($this->printerAddress);
        $this->clock->sleep(60);
        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        self::assertSame([false], $this->reprintFlags());
    }

    /** The lock of a request that is done must never hold back an order that is open again. */
    public function testReopenedOrderPrintsAlthoughItsRequestIsDone(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->openGap('storing fails');
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());

        $this->shopware->setState('10001', 'open');
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
    }

    public function testPrintingByHandWorksAlthoughTheRequestIsDone(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->openGap('storing fails');
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand('10001', true));
        $this->work();
        self::assertSame(['10001'], $this->printed());
    }

    /** The worker was killed after it had locked the request, before anything was printed. */
    public function testRequestWhosePrintWasKilledPrintsWhenItsJobIsHandedOutAgain(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->shopware->setState('10001', 'in_progress');
        $job = new PrintOrderCommand('10001', true, '2027-01-02T12:00:00.000Z');
        $this->killWhilePrinting($job);

        // the queue hands out the job of a dead worker again after an hour
        $this->ageLocks(3600);
        static::getContainer()->get(MessageBusInterface::class)->dispatch($job);
        $this->work();

        self::assertSame(['10001'], $this->printed());
    }

    public function testKilledFirstPrintDoesNotSwallowTheRequestWhenTheOrderIsMovedOnByHand(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->killWhilePrinting(new PrintOrderCommand('10001', true));
        $this->shopware->setState('10001', 'in_progress');

        $this->tick();
        $this->ageLocks(601);
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    /** Nobody waits an hour for a receipt: the second press answers the first one too, whose job is still in the queue. */
    #[DataProvider('afterThePrint')]
    public function testKilledRequestThatWasPressedAgainPrintsOnce(string $gap): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->shopware->setState('10001', 'in_progress');
        $killed = new PrintOrderCommand('10001', true, '2027-01-02T12:00:00.000Z');
        $this->killWhilePrinting($killed);

        $this->clock->modify('2027-01-02 12:01:00');
        $this->shopware->setField('10001', self::REQUEST, 'clock behind' === $gap ? '2027-01-02T12:01:30.000Z' : '2027-01-02T12:01:00.000Z');
        $this->openGap($gap);
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());

        $this->clock->modify('2027-01-02 13:00:00');
        $this->ageLocks(3600);
        static::getContainer()->get(MessageBusInterface::class)->dispatch($killed);
        $this->work();
        $this->tick(2);

        self::assertSame([], $this->printed());
    }

    /** The job of the older request comes first, e.g. after a retry: its receipt answers both. */
    #[DataProvider('afterThePrint')]
    public function testOlderRequestPrintedWhileANewerOneIsPendingAnswersBoth(string $gap): void
    {
        $this->shopware->add('10001', [self::REQUEST => 'clock behind' === $gap ? '2027-01-02T12:00:30.000Z' : '2027-01-02T12:00:00.000Z']);
        $this->shopware->setState('10001', 'in_progress');
        $this->openGap($gap);

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand('10001', true, '2027-01-02T11:59:00.000Z'));
        $this->poll();
        self::assertSame(['10001', '10001'], $this->queued());
        $this->work();
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    /** @return iterable<string, array{string}> */
    public static function afterThePrint(): iterable
    {
        yield 'print time stored' => ['none'];
        yield 'storing the print time fails' => ['storing fails'];
        yield 'poll before the print time is stored' => ['poll in between'];
        yield 'clock of the printer 30 s behind' => ['clock behind'];
    }

    /** The poll forgets a request after 24 hours, its job does not: only a print answers it. */
    public function testRequestThatGrewOldInTheQueueStillPrints(): void
    {
        $this->shopware->add('10001', ['shopbite_printed_at' => '2027-01-02T11:00:00+00:00', self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->shopware->setState('10001', 'in_progress');
        $this->poll();

        $this->clock->modify('2027-01-03 13:00:00');
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    public function testRequestsOwnJobIsRetriedUntilThePrinterIsBack(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->shopware->setState('10001', 'in_progress');
        $this->switchPrinterOff();
        $this->tick(3);

        $this->printer = stream_socket_server($this->printerAddress);
        $this->clock->sleep(60);
        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        self::assertSame([true], $this->reprintFlags());
    }

    public function testRequestStaysLockedLongAfterThePrint(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->openGap('storing fails');
        $this->tick();
        self::assertSame(['10001'], $this->printed());

        $this->ageLocks(24 * 3600);
        $this->tick();
        self::assertSame([], $this->printed());
    }

    /** Longer than the lock lasts: nobody took it, so it is taken back, but the log says so. */
    public function testPrintThatOutlivesItsLockIsLoggedAndLockedAgain(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->shopware->before = function (RequestInterface $request): void {
            if ('PATCH' === $request->getMethod()) {
                $this->ageLocks(601);
                throw new \RuntimeException('Shopware down');
            }
        };

        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        self::assertCount(1, array_filter(
            $this->logger->recordsOfLevel('warning'),
            static fn (array $record) => str_contains($record['message'], 'took longer'),
        ));
    }

    public function testLockTakenByAnotherProcessDuringASlowPrintIsLogged(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->shopware->before = function (RequestInterface $request): void {
            if ('PATCH' === $request->getMethod()) {
                $this->ageLocks(601);
                $key = 'reprinted-'.md5('10001'.'2027-01-02T12:00:00.000Z');
                self::assertTrue(static::getContainer()->get(LockFactory::class)->createLock($key, 600, false)->acquire());
            }
        };

        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        $warnings = $this->logger->recordsOfLevel('warning');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('could not be kept locked', $warnings[0]['message']);
        self::assertStringContainsString('LockConflictedException', $warnings[0]['context']['error']);
    }

    public function testDryRunDoesNotUseUpAPrintRequest(): void
    {
        $this->startPrintService('dummy://');
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->shopware->setState('10001', 'in_progress');
        $this->tick(2);

        $this->startPrintService($this->printerAddress);
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    /** A request counts for 24 hours, also for an order that waits. */
    public function testForgottenPrintRequestDoesNotMakeAWaitingOrderDue(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-02T14:00:00+01:00', self::REQUEST => '2027-01-01T11:59:59.000Z']);
        $this->shopware->add('10002', [self::FIELD => '2027-01-02T14:00:00+01:00', self::REQUEST => '2027-01-01T12:00:00.000Z']);

        $this->tick(2);
        self::assertSame(['10002'], $this->printed());
        self::assertSame('open', $this->shopware->state('10001'));

        $this->clock->modify('2027-01-02 13:00:00');
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());
    }

    public function testFullPageWithoutAPositionIsLoggedAndItsOrdersPrint(): void
    {
        $this->shopware->withoutAutoIncrement = true;
        $this->shopware->add('10001');
        $this->addWaitingOrders(48);
        $this->shopware->add('10002');
        $this->shopware->add('10003');

        $this->poll();

        self::assertSame(['10001', '10002'], $this->queued());
        self::assertCount(1, $this->logger->recordsOfLevel('error'));
        self::assertStringContainsString('autoIncrement', $this->logger->recordsOfLevel('error')[0]['message']);
    }

    public function testShortPageWithoutAPositionIsFine(): void
    {
        $this->shopware->withoutAutoIncrement = true;
        $this->shopware->add('10001');

        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
        self::assertSame([], $this->logger->recordsOfLevel('error'));
    }

    public function testPrintingAWaitingOrderByHand(): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00']);

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand('10001', true));
        $this->work();

        self::assertSame(['10001'], $this->printed());
    }

    /** "Jetzt drucken" on the evening before; the receipt goes by the day it really prints, not by the one it was queued. */
    #[DataProvider('eveningBefore')]
    public function testReceiptOfAnotherDaySaysNotTodayByTheTimeItPrints(string $requestedAt, bool $isPrinterOff, string $expected): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-04T06:00:00+01:00', 'shopbite_wished_at' => '2027-01-04T18:30:00+01:00']);
        $this->clock->modify($requestedAt);
        $this->shopware->setField('10001', self::REQUEST, $this->clock->now()->format('Y-m-d\TH:i:s.v\Z'));
        if ($isPrinterOff) {
            $this->switchPrinterOff();
            $this->tick();
            $this->printer = stream_socket_server($this->printerAddress);
            $this->clock->sleep(60);
        }
        $this->tick(2);

        self::assertSame([$expected], $this->printed('/\x1DB\x01 {4,5}(NICHT HEUTE|VORBESTELLUNG) {4,5}\n/'));
    }

    /** @return iterable<string, array{string, bool, string}> requested at (UTC, an hour behind the shop), printer off, first line of the block */
    public static function eveningBefore(): iterable
    {
        yield 'printed at once' => ['2027-01-03 22:59:30', false, 'NICHT HEUTE'];
        yield 'retried, still the evening before' => ['2027-01-03 22:50:00', true, 'NICHT HEUTE'];
        yield 'retried, printed after midnight' => ['2027-01-03 22:59:30', true, 'VORBESTELLUNG'];
    }

    public function testDryRunKeepsWaitingOrdersBack(): void
    {
        $this->startPrintService('dummy://');
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->shopware->add('10002');

        $this->tick(2);

        self::assertCount(1, glob(self::RECEIPT_DIR.'*'));
        self::assertCount(1, glob(self::RECEIPT_DIR.'10002_*'));
        self::assertSame('open', $this->shopware->state('10002'));
    }

    #[DataProvider('closed')]
    public function testJobOfThePollDoesNotPrintAnOrderThatIsNoLongerOpen(string $state): void
    {
        $this->shopware->add('10001');
        $this->poll();
        $this->shopware->setState('10001', $state);

        $this->work();
        $this->tick(2);

        self::assertSame([], $this->printed());
        self::assertSame($state, $this->shopware->state('10001'));
        self::assertSame([], $this->queued());
        self::assertSame(1, $this->skippedJobs());
        self::assertSame([], $this->logger->recordsOfLevel('warning'));

        // the skipped job gave its lock back: a reopened order prints with the very next poll
        $this->shopware->setState('10001', 'open');
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
    }

    #[DataProvider('closed')]
    public function testOrderClosedWhileThePrinterIsOffDoesNotPrintWhenItIsBack(string $state): void
    {
        $this->shopware->add('10001');
        $this->switchPrinterOff();
        $this->tick(3);
        $this->shopware->setState('10001', $state);

        $this->printer = stream_socket_server($this->printerAddress);
        $this->clock->sleep(60);
        $this->tick(3);

        self::assertSame([], $this->printed());
        self::assertSame($state, $this->shopware->state('10001'));
        self::assertSame(1, $this->skippedJobs());
    }

    /** @return iterable<string, array{string}> */
    public static function closed(): iterable
    {
        yield 'in progress' => ['in_progress'];
        yield 'completed' => ['completed'];
        yield 'cancelled' => ['cancelled'];
        yield 'a state of the shop' => ['in_the_oven'];
    }

    public function testCancelledAndReopenedWhileItsJobWaitsPrintsOnce(): void
    {
        $this->shopware->add('10001');
        $this->switchPrinterOff();
        $this->tick();
        $this->shopware->setState('10001', 'cancelled');
        $this->poll();
        $this->shopware->setState('10001', 'open');

        $this->printer = stream_socket_server($this->printerAddress);
        $this->clock->sleep(60);
        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
    }

    /** Nothing is lost by that: the poll finds the order again when it is due. */
    public function testPrintTimeMovedBackAfterTheOrderWasQueuedPrintsAtTheNewTime(): void
    {
        $this->shopware->add('10001');
        $this->switchPrinterOff();
        $this->tick();
        $this->shopware->setField('10001', self::FIELD, '2027-01-02T14:00:00+01:00');
        $this->printer = stream_socket_server($this->printerAddress);
        $this->passTime(60);
        $this->tick(2);

        self::assertSame([], $this->printed());
        self::assertSame('open', $this->shopware->state('10001'));
        self::assertSame([], $this->queued());
        self::assertSame(1, $this->skippedJobs('not due yet'));

        // the job gave its lock back
        $this->clock->modify('2027-01-02 13:00:00');
        $this->tick(3);
        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
    }

    #[DataProvider('afterThePrint')]
    public function testKilledFirstPrintOfAnOrderMovedOnAndRequestedPrintsOnce(string $gap): void
    {
        $this->shopware->add('10001');
        $this->poll();
        $killed = $this->takeJobs();
        $this->killWhilePrinting(new PrintOrderCommand('10001', true));
        $this->shopware->setState('10001', 'in_progress');

        $this->clock->modify('2027-01-02 12:01:00');
        $this->shopware->setField('10001', self::REQUEST, 'clock behind' === $gap ? '2027-01-02T12:01:30.000Z' : '2027-01-02T12:01:00.000Z');
        $this->openGap($gap);
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());

        $this->clock->modify('2027-01-02 13:00:00');
        $this->ageLocks(3600);
        $this->handOutAgain($killed);
        $this->work();
        $this->tick(2);

        self::assertSame([], $this->printed());
    }

    public function testKilledFirstPrintOfAnOrderThatIsStillOpenPrintsWhenItsJobIsHandedOutAgain(): void
    {
        $this->shopware->add('10001');
        $this->poll();
        $killed = $this->takeJobs();
        $this->killWhilePrinting(new PrintOrderCommand('10001', true));
        $this->tick();
        self::assertSame([], $this->printed());

        $this->ageLocks(3600);
        $this->handOutAgain($killed);
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    /** The receipt is out and the order in progress, but the queue never heard that the job is done. */
    public function testJobKilledAfterItsReceiptPrintsNoSecondOne(): void
    {
        $this->shopware->add('10001');
        $this->poll();
        $job = $this->takeJobs();
        $this->handOutAgain($job);
        $this->work();
        self::assertSame(['10001'], $this->printed());

        $this->handOutAgain($job);
        $this->work();

        self::assertSame([], $this->printed());
    }

    /** The poll has read the order as open, then its running job finishes, then the poll queues it again. */
    public function testPollThatOverlapsTheRunningJobPrintsOnce(): void
    {
        $this->shopware->add('10001');
        $this->poll();
        $this->shopware->after = function (RequestInterface $request): void {
            if ('/api/search/order' === $request->getUri()) {
                $this->shopware->after = null;
                $this->work();
            }
        };
        $this->poll();
        self::assertSame(['10001'], $this->queued(), 'queued a second time');

        $this->work();
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
        self::assertSame(1, $this->skippedJobs());
    }

    /** "Jetzt drucken" was pressed, then the order left the state open: the receipt is still wanted, once. */
    #[DataProvider('twoJobs')]
    public function testPendingRequestOfAnOrderThatWasClosedPrintsOnce(bool $jobOfThePollFirst, string $gap): void
    {
        $this->shopware->add('10001');
        $this->poll();
        $jobs = $this->takeJobs();
        $this->shopware->setState('10001', 'cancelled');
        $this->shopware->setField('10001', self::REQUEST, 'clock behind' === $gap ? '2027-01-02T12:00:30.000Z' : '2027-01-02T12:00:00.000Z');
        $this->poll();
        $jobs = [...$jobs, ...$this->takeJobs()];
        self::assertCount(2, $jobs);
        $this->openGap($gap);

        $this->handOutAgain($jobOfThePollFirst ? $jobs : array_reverse($jobs));
        $this->work();
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    /** @return iterable<string, array{bool, string}> */
    public static function twoJobs(): iterable
    {
        foreach (self::afterThePrint() as $name => [$gap]) {
            yield 'job of the poll first, '.$name => [true, $gap];
            yield 'job of the request first, '.$name => [false, $gap];
        }
    }

    /** No poll finds a request after 24 hours, so the waiting job is the only one left to answer it. */
    public function testJobOfThePollAnswersARequestThePollHasForgotten(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->poll();
        $this->shopware->setState('10001', 'in_progress');

        $this->clock->modify('2027-01-03 13:00:00');
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    /** The request is locked by a print that was killed: its own job brings the receipt once the lock is over. */
    public function testJobOfThePollLeavesARequestThatIsBeingPrintedAlone(): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->poll();
        $this->shopware->setState('10001', 'in_progress');
        $this->killWhilePrinting(new PrintOrderCommand('10001', true, '2027-01-02T12:00:00.000Z'));

        $this->tick();
        self::assertSame([], $this->printed());

        $this->ageLocks(601);
        $this->tick(2);
        self::assertSame(['10001'], $this->printed());
    }

    #[DataProvider('closed')]
    public function testPrintingByHandPrintsInEveryState(string $state): void
    {
        $this->shopware->add('10001');
        $this->shopware->setState('10001', $state);
        $this->switchPrinterOff();
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand('10001', true));
        $this->tick(2);

        $this->printer = stream_socket_server($this->printerAddress);
        $this->clock->sleep(60);
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
        self::assertSame($state, $this->shopware->state('10001'));
    }

    #[DataProvider('closed')]
    public function testRequestPrintsInEveryState(string $state): void
    {
        $this->shopware->add('10001', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->shopware->setState('10001', $state);

        $this->tick(3);

        self::assertSame(['10001'], $this->printed());
        self::assertSame($state, $this->shopware->state('10001'));
    }

    public function testPrintedByHandWhileTheJobOfThePollWaitsPrintsOnce(): void
    {
        $this->shopware->add('10001');
        $this->poll();
        $waiting = $this->takeJobs();
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand('10001', true));
        $this->work();
        $this->handOutAgain($waiting);
        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
    }

    /** The receipt is out when the order is set to "in progress"; the job is retried when that fails. */
    #[DataProvider('failingInProgress')]
    public function testReceiptsWhenSettingTheOrderInProgressFails(string $hook, ?string $state, int $receipts): void
    {
        $this->shopware->add('10001');
        $this->shopware->{$hook} = function (RequestInterface $request) use ($hook, $state): void {
            if (str_ends_with($request->getUri(), '/state/process')) {
                $this->shopware->{$hook} = null;
                null === $state || $this->shopware->setState('10001', $state);
                throw new \RuntimeException('Shopware down');
            }
        };

        $this->tick(5);

        self::assertCount($receipts, $this->printed());
    }

    /** @return iterable<string, array{string, string|null, int}> */
    public static function failingInProgress(): iterable
    {
        yield 'the order stays open: printed again (known limit)' => ['before', null, 2];
        yield 'Shopware did it, only the answer was lost' => ['after', null, 1];
        yield 'cancelled during the print, so Shopware refuses' => ['before', 'cancelled', 1];
    }

    /** The queue survives an update, so it may hold jobs the released version wrote. */
    #[DataProvider('jobsOfTheReleasedVersion')]
    public function testJobQueuedByTheReleasedVersion(string $job, string $number, string $state, array $receipts): void
    {
        $this->shopware->add($number, 'request' === $job ? [self::REQUEST => '2026-12-29T07:46:17.000Z'] : []);
        $this->shopware->setState($number, $state);

        $this->queue->send(new PhpSerializer()->decode(['body' => self::jobOfTheReleasedVersion($job)]));
        $this->work();

        self::assertSame($receipts, $this->printed());
        self::assertSame([], $this->queued());
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function jobsOfTheReleasedVersion(): iterable
    {
        yield 'poll, still open' => ['poll', '10001', 'open', ['10001']];
        yield 'poll, cancelled' => ['poll', '10001', 'cancelled', []];
        yield 'request' => ['request', '10002', 'in_progress', ['10002']];
        yield 'by hand' => ['hand', '10003', 'completed', ['10003']];
    }

    #[DataProvider('jobsForAWaitingOrder')]
    public function testJobQueuedByTheReleasedVersionForAnOrderThatWaitsNow(string $job, string $number, array $receipts): void
    {
        $this->shopware->add($number, [self::FIELD => '2027-01-09T17:00:00+01:00'] + ('request' === $job ? [self::REQUEST => '2026-12-29T07:46:17.000Z'] : []));

        $this->queue->send(new PhpSerializer()->decode(['body' => self::jobOfTheReleasedVersion($job)]));
        $this->work();

        self::assertSame($receipts, $this->printed());
        self::assertSame([], $this->queued());
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function jobsForAWaitingOrder(): iterable
    {
        yield 'poll: comes when it is due' => ['poll', '10001', []];
        yield 'request' => ['request', '10002', ['10002']];
        yield 'by hand' => ['hand', '10003', ['10003']];
    }

    /**
     * After a rollback the released version reads the jobs of this one, and it fails on a class or a
     * property it does not know: what is written must not differ but in the values.
     */
    #[DataProvider('jobsForTheReleasedVersion')]
    public function testJobsAreWrittenAsTheReleasedVersionWritesThem(string $job, string $number): void
    {
        $this->shopware->add($number, 'request' === $job ? [self::REQUEST => '2026-12-29T07:46:17.000Z'] : []);
        $this->clock->modify('2026-12-29 07:46:20');
        'poll' === $job || $this->shopware->setState($number, 'in_progress');
        'hand' === $job ? static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand($number, true)) : $this->poll();
        $jobs = $this->takeJobs();
        self::assertCount(1, $jobs);

        $written = new PhpSerializer()->encode($jobs[0]->withoutAll(TransportMessageIdStamp::class))['body'];

        // the end of the lock and its token
        $values = ['/d:\d+\.?\d*;/', '#[\w+/]{43}=#'];
        self::assertSame(preg_replace($values, '', self::jobOfTheReleasedVersion($job)), preg_replace($values, '', $written));
    }

    /** @return iterable<string, array{string, string}> */
    public static function jobsForTheReleasedVersion(): iterable
    {
        yield 'poll' => ['poll', '10001'];
        yield 'request' => ['request', '10002'];
        yield 'by hand' => ['hand', '10003'];
    }

    /** Taken from the queue of v1.3.0, column messenger_messages.body. */
    private static function jobOfTheReleasedVersion(string $job): string
    {
        return rtrim((string) file_get_contents(__DIR__.'/../Fixtures/queue-v1.3.0/'.$job.'.txt'));
    }

    /** Shopware does not enforce unique order numbers, and a job knows its order by the number only. */
    #[DataProvider('whichOneFirst')]
    public function testOpenOrderThatSharesItsNumberWithAClosedOnePrintsOnce(bool $closedFirst): void
    {
        $closedFirst && $this->addOrderOfOneNumber('closed', 'completed', '09:00');
        $this->addOrderOfOneNumber('open', 'open', '10:00');
        $closedFirst || $this->addOrderOfOneNumber('closed', 'completed', '09:00');

        $this->tick(3);

        self::assertSame(['10:00'], $this->printedTimes());
        self::assertSame('in_progress', $this->shopware->state('open'));
        self::assertNotNull($this->shopware->field('open', 'shopbite_printed_at'));
        self::assertSame('completed', $this->shopware->state('closed'));
        self::assertNull($this->shopware->field('closed', 'shopbite_printed_at'));
        $warnings = $this->logger->recordsOfLevel('warning');
        self::assertCount(1, $warnings);
        self::assertSame(['orderNumber' => '10001', 'count' => 2, 'id' => 'id-open'], $warnings[0]['context']);
    }

    /** @return iterable<string, array{bool}> */
    public static function whichOneFirst(): iterable
    {
        yield 'Shopware returns the closed one first' => [true];
        yield 'Shopware returns the open one first' => [false];
    }

    public function testTwoOpenOrdersOfOneNumberBothPrintOnce(): void
    {
        $this->addOrderOfOneNumber('a', 'open', '09:00');
        $this->addOrderOfOneNumber('b', 'open', '10:00');
        $this->switchPrinterOff();
        $this->tick();

        $this->printer = stream_socket_server($this->printerAddress);
        $this->clock->sleep(60);
        $this->tick(4);

        self::assertSame(['09:00', '10:00'], $this->printedTimes());
        self::assertSame('in_progress', $this->shopware->state('a'));
        self::assertSame('in_progress', $this->shopware->state('b'));
    }

    public function testOrderForLaterIsNotPrintedInPlaceOfADueOneOfTheSameNumber(): void
    {
        $this->addOrderOfOneNumber('later', 'open', '09:00', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->addOrderOfOneNumber('due', 'open', '10:00');

        $this->tick(3);
        self::assertSame(['10:00'], $this->printedTimes());
        self::assertSame('open', $this->shopware->state('later'));

        $this->clock->modify('2027-01-09 16:00:00');
        $this->tick(3);
        self::assertSame(['09:00'], $this->printedTimes());
    }

    /**
     * The job was queued for an order that is closed by the time it runs. Another order with its number
     * waits for its own print time: that one must neither come out early nor get lost.
     */
    #[DataProvider('leftoverJobs')]
    public function testLeftoverJobDoesNotPrintAWaitingOrderOfTheSameNumber(string $event, array $receipts): void
    {
        $this->addOrderOfOneNumber('waiting', 'open', '10:00', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->addOrderOfOneNumber('due', 'open', '09:00');

        switch ($event) {
            case 'cancelled while the printer is off':
                $this->switchPrinterOff();
                $this->tick(2);
                $this->shopware->setState('due', 'cancelled');
                $this->printer = stream_socket_server($this->printerAddress);
                $this->clock->sleep(60);
                break;
            case 'answer to "in progress" lost':
                $this->shopware->after = function (RequestInterface $request): void {
                    if (str_ends_with($request->getUri(), '/state/process')) {
                        $this->shopware->after = null;
                        throw new \RuntimeException('Shopware down');
                    }
                };
                break;
            case 'killed and moved on by hand':
                $this->poll();
                $killed = $this->takeJobs();
                $this->killWhilePrinting(new PrintOrderCommand('10001', true));
                $this->shopware->setState('due', 'in_progress');
                $this->ageLocks(3600);
                $this->handOutAgain($killed);
                break;
            case 'poll overlaps the running job':
                $this->poll();
                $this->shopware->after = function (RequestInterface $request): void {
                    if ('/api/search/order' === $request->getUri()) {
                        $this->shopware->after = null;
                        $this->work();
                    }
                };
                break;
            case 'printed by hand':
                $this->shopware->setState('due', 'completed');
                static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand('10001', true));
                break;
        }
        $this->tick(4);

        self::assertSame($receipts, $this->printedTimes());
        self::assertSame('open', $this->shopware->state('waiting'));

        $this->clock->modify('2027-01-09 16:00:00');
        $this->tick(3);
        self::assertSame(['10:00'], $this->printedTimes(), 'when it is due');
        self::assertSame('in_progress', $this->shopware->state('waiting'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function leftoverJobs(): iterable
    {
        yield 'cancelled while the printer is off' => ['cancelled while the printer is off', []];
        yield 'answer to "in progress" lost' => ['answer to "in progress" lost', ['09:00']];
        yield 'killed and moved on by hand' => ['killed and moved on by hand', []];
        yield 'poll overlaps the running job' => ['poll overlaps the running job', ['09:00']];
        yield 'printed by hand' => ['printed by hand', ['09:00']];
    }

    /** The poll forgets a request after 24 hours, so it does not make the order due for a job either. */
    #[DataProvider('statesOfTheOther')]
    public function testForgottenRequestOfAWaitingOrderDoesNotPrintItInPlaceOfAnotherOne(string $state, array $receipts): void
    {
        $this->addOrderOfOneNumber('waiting', 'open', '10:00', [self::FIELD => '2027-01-09T17:00:00+01:00', self::REQUEST => '2027-01-01T11:00:00.000Z']);
        $this->addOrderOfOneNumber('due', 'open', '09:00');
        $this->poll();
        $this->shopware->setState('due', $state);

        $this->tick(3);

        self::assertSame($receipts, $this->printedTimes());
        self::assertSame('open', $this->shopware->state('waiting'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function statesOfTheOther(): iterable
    {
        yield 'other one still open' => ['open', ['09:00']];
        yield 'other one cancelled' => ['cancelled', []];
    }

    public function testRequestForTheLaterOfTwoWaitingOrdersPrintsOnlyThatOne(): void
    {
        $this->addOrderOfOneNumber('earlier', 'open', '09:00', [self::FIELD => '2027-01-08T17:00:00+01:00']);
        $this->addOrderOfOneNumber('later', 'open', '10:00', [self::FIELD => '2027-01-09T17:00:00+01:00', self::REQUEST => '2027-01-02T12:00:00.000Z']);

        $this->tick(3);

        self::assertSame(['10:00'], $this->printedTimes());
        self::assertSame('open', $this->shopware->state('earlier'));
    }

    /** @param array<string, mixed> $otherFields */
    #[DataProvider('otherOrders')]
    public function testRequestPrintsTheOrderItWasMadeFor(string $otherState, array $otherFields, array $receipts): void
    {
        $this->addOrderOfOneNumber('other', $otherState, '09:00', $otherFields);
        $this->addOrderOfOneNumber('requested', 'completed', '10:00', [self::REQUEST => '2027-01-02T12:00:00.000Z']);

        $this->tick(4);

        self::assertEqualsCanonicalizing($receipts, $this->printedTimes());
        self::assertSame('completed', $this->shopware->state('requested'));
        self::assertNotNull($this->shopware->field('requested', 'shopbite_printed_at'));
        self::assertSame(\count($receipts) > 1, null !== $this->shopware->field('other', 'shopbite_printed_at'));
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>}> */
    public static function otherOrders(): iterable
    {
        yield 'other one closed' => ['completed', [], ['10:00']];
        yield 'other one open, for later' => ['open', [self::FIELD => '2027-01-09T17:00:00+01:00'], ['10:00']];
        yield 'other one open and due' => ['open', [], ['09:00', '10:00']];
        yield 'both requested' => ['cancelled', [self::REQUEST => '2027-01-02T11:59:00.000Z'], ['09:00', '10:00']];
    }

    /** The first request looks pending for good then, and must not stand in for the second one. */
    public function testRequestsOfTwoOrdersWithOneNumberBothPrintWhenStoringThePrintTimeFails(): void
    {
        $this->addOrderOfOneNumber('a', 'completed', '09:00', [self::REQUEST => '2027-01-02T11:59:00.000Z']);
        $this->addOrderOfOneNumber('b', 'completed', '10:00', [self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->openGap('storing fails');

        $this->tick(4);

        self::assertSame(['09:00', '10:00'], $this->printedTimes());
    }

    /**
     * The job was queued for an order that was due. When it runs, every order of the number waits, so it prints
     * none of them: each one comes out when it is due.
     */
    #[DataProvider('ordersThatAllWait')]
    public function testLeftoverJobPrintsNoneWhenEveryOrderOfItsNumberWaits(string $event, bool $otherFirst): void
    {
        $otherFirst && $this->addOrderOfOneNumber('other', 'open', '10:00', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->addOrderOfOneNumber('queued', 'open', '09:00');
        $otherFirst || $this->addOrderOfOneNumber('other', 'open', '10:00', [self::FIELD => '2027-01-09T17:00:00+01:00']);
        $this->poll();
        match ($event) {
            'print time moved back' => $this->shopware->setField('queued', self::FIELD, '2027-01-08T17:00:00+01:00'),
            'deleted' => $this->shopware->delete('queued'),
            'without a delivery' => $this->shopware->withoutDelivery = ['queued'],
        };

        $this->tick(3);
        self::assertSame([], $this->printedTimes());
        self::assertSame('open', $this->shopware->state('other'));
        self::assertGreaterThan(0, $this->skippedJobs('not due yet'));
        self::assertSame(0, $this->skippedJobs());

        $this->clock->modify('2027-01-08 16:00:00');
        $this->tick(3);
        self::assertSame('print time moved back' === $event ? ['09:00'] : [], $this->printedTimes());
        $this->clock->modify('2027-01-09 16:00:00');
        $this->tick(3);
        self::assertSame(['10:00'], $this->printedTimes());
        self::assertSame('in_progress', $this->shopware->state('other'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function ordersThatAllWait(): iterable
    {
        foreach (['print time moved back', 'deleted', 'without a delivery'] as $event) {
            yield $event.', Shopware returns the other one first' => [$event, true];
            yield $event.', Shopware returns it first' => [$event, false];
        }
    }

    #[DataProvider('whichOneFirst')]
    public function testPrintTimeMovedBackNextToAClosedOrderIsLoggedAsThat(bool $closedFirst): void
    {
        $closedFirst && $this->addOrderOfOneNumber('closed', 'completed', '09:00');
        $this->addOrderOfOneNumber('open', 'open', '10:00');
        $closedFirst || $this->addOrderOfOneNumber('closed', 'completed', '09:00');
        $this->poll();
        $this->shopware->setField('open', self::FIELD, '2027-01-02T14:00:00+01:00');

        $this->work();
        self::assertSame([], $this->printedTimes());
        self::assertSame(1, $this->skippedJobs('not due yet'));
        self::assertSame(0, $this->skippedJobs());

        $this->clock->modify('2027-01-02 13:00:00');
        $this->tick(3);
        self::assertSame(['10:00'], $this->printedTimes());
    }

    /** The poll forgets the request after 24 hours, but the job it queued before that still answers it. */
    #[DataProvider('requestsThatRunOut')]
    public function testRequestThatRunsOutWhileItsJobWaitsStillPrintsItsOrder(?string $otherState, bool $otherFirst, int $seconds): void
    {
        $other = fn () => $this->addOrderOfOneNumber('other', (string) $otherState, '09:00', [self::FIELD => '2027-01-08T17:00:00+01:00']);
        null !== $otherState && $otherFirst && $other();
        $this->addOrderOfOneNumber('requested', 'open', '10:00', [self::FIELD => '2027-01-09T17:00:00+01:00', self::REQUEST => '2027-01-02T12:00:00.000Z']);
        null !== $otherState && !$otherFirst && $other();
        $this->clock->modify('2027-01-03 11:59:50');
        $this->switchPrinterOff();
        $this->tick();

        $this->printer = stream_socket_server($this->printerAddress);
        $this->passTime($seconds);
        $this->tick(3);

        self::assertSame(['10:00'], $this->printedTimes());
        self::assertSame('in_progress', $this->shopware->state('requested'));
        null === $otherState || self::assertSame($otherState, $this->shopware->state('other'));
    }

    /** @return iterable<string, array{string|null, bool, int}> */
    public static function requestsThatRunOut(): iterable
    {
        foreach (['after a minute' => 60, 'service off for two days' => 2 * 86400] as $time => $seconds) {
            yield $time.', alone' => [null, false, $seconds];
            foreach (['open' => 'other one waits', 'cancelled' => 'other one closed'] as $state => $name) {
                yield $time.', '.$name.', returned first' => [$state, true, $seconds];
                yield $time.', '.$name.', returned last' => [$state, false, $seconds];
            }
        }
    }

    /** The request was young enough for the poll and runs out before the job has its answer. */
    #[DataProvider('slowAnswers')]
    public function testRequestThatRunsOutWhileShopwareAnswersStillPrintsItsOrder(string $hook, int $seconds): void
    {
        $this->shopware->add('10001', [self::FIELD => '2027-01-09T17:00:00+01:00', self::REQUEST => '2027-01-02T12:00:00.000Z']);
        $this->clock->modify('2027-01-03 11:59:59');
        $this->shopware->{$hook} = function (RequestInterface $request) use ($seconds): void {
            '/api/search/order-delivery' !== $request->getUri() || $this->clock->sleep($seconds);
        };

        $this->tick(2);

        self::assertSame(['10001'], $this->printed());
        self::assertSame('in_progress', $this->shopware->state('10001'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function slowAnswers(): iterable
    {
        foreach (['before', 'after'] as $hook) {
            yield '8 seconds '.$hook.' Shopware reads the order' => [$hook, 8];
            yield '2 minutes '.$hook.' Shopware reads the order' => [$hook, 120];
        }
    }

    /** The job of a request may not print a waiting order in place of its own, which is gone. */
    #[DataProvider('forgottenRequests')]
    public function testJobOfARequestWhoseOrderIsGoneDoesNotPrintAWaitingOne(array $fields): void
    {
        $this->addOrderOfOneNumber('gone', 'completed', '09:00', [self::REQUEST => '2027-01-02T11:59:00.000Z']);
        $this->addOrderOfOneNumber('waiting', 'open', '10:00', [self::FIELD => '2027-01-09T17:00:00+01:00', ...$fields]);
        $this->poll();
        $this->shopware->delete('gone');

        $this->tick(2);

        self::assertSame([], $this->printedTimes());
        self::assertSame('open', $this->shopware->state('waiting'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function forgottenRequests(): iterable
    {
        yield 'never requested' => [[]];
        yield 'request the poll has forgotten' => [[self::REQUEST => '2027-01-01T11:00:00.000Z']];
    }

    #[DataProvider('whichWaitingOneFirst')]
    public function testPrintingByHandTakesTheWaitingOrderThatIsDueFirst(bool $laterFirst): void
    {
        // the text order of the two is the other way round
        $later = fn () => $this->addOrderOfOneNumber('later', 'open', '10:00', [self::FIELD => '2027-01-09T00:30:00+01:00', self::REQUEST => '2027-01-01T11:00:00.000Z']);
        $laterFirst && $later();
        $this->addOrderOfOneNumber('sooner', 'open', '09:00', [self::FIELD => '2027-01-09T01:00:00+02:00']);
        $laterFirst || $later();

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand('10001', true));
        $this->work();

        self::assertSame(['09:00'], $this->printedTimes());
        self::assertSame('open', $this->shopware->state('later'));
    }

    /** @return iterable<string, array{bool}> */
    public static function whichWaitingOneFirst(): iterable
    {
        yield 'Shopware returns the later one first' => [true];
        yield 'Shopware returns the sooner one first' => [false];
    }

    #[DataProvider('byHand')]
    public function testPrintingByHandANumberOfTwoOrdersPrefersTheOpenOne(string $firstState, string $secondState, string $receipt): void
    {
        $this->addOrderOfOneNumber('first', $firstState, '09:00');
        $this->addOrderOfOneNumber('second', $secondState, '10:00');

        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOrderCommand('10001', true));
        $this->work();

        self::assertSame([$receipt], $this->printedTimes());
        self::assertCount(1, $this->logger->recordsOfLevel('warning'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function byHand(): iterable
    {
        yield 'second one open' => ['completed', 'open', '10:00'];
        yield 'both closed: as before' => ['completed', 'cancelled', '09:00'];
    }

    /**
     * An order 10001 that is told apart from the others by the time it was placed.
     *
     * @param array<string, mixed> $customFields
     */
    private function addOrderOfOneNumber(string $key, string $state, string $time, array $customFields = []): void
    {
        $this->shopware->add('10001', $customFields, '2027-01-02T'.$time.':00.000+01:00', $key);
        $this->shopware->setState($key, $state);
    }

    /** @return list<string> the time of the order on every receipt the printer got since the last call */
    private function printedTimes(): array
    {
        return $this->printed('/Bestellzeitpunkt: \S+ (\d+:\d+)/');
    }

    /** Why shopbite_printed_at is not, or not yet, newer than the request after a print. */
    private function openGap(string $gap): void
    {
        $polled = false;
        $this->shopware->before = match ($gap) {
            'storing fails' => static function (RequestInterface $request): void {
                'PATCH' !== $request->getMethod() || throw new \RuntimeException('Shopware down');
            },
            'poll in between' => function (RequestInterface $request) use (&$polled): void {
                if ('PATCH' === $request->getMethod() && !$polled) {
                    $polled = true;
                    $this->poll();
                }
            },
            'clock behind', 'none' => null,
        };
    }

    /** @return list<bool> of every "printed" line in the log */
    private function reprintFlags(): array
    {
        return array_values(array_map(
            static fn (array $record) => $record['context']['reprint'],
            array_filter($this->logger->recordsOfLevel('notice'), static fn (array $record) => 'Order {orderNumber} printed.' === $record['message']),
        ));
    }

    /** The print stops for good halfway: nothing after it runs, no lock is released. */
    private function killWhilePrinting(PrintOrderCommand $job): void
    {
        $container = static::getContainer();
        $printer = self::createStub(PrintOrderProcessorInterface::class);
        $printer->method('__invoke')->willReturnCallback(static fn () => \Fiber::suspend('printing'));
        $handler = new PrintOrderHandler($container->get(OrderRepository::class), $printer, $this->logger, $container->get(LockFactory::class));

        $process = new \Fiber(static fn () => $handler($job));
        self::assertSame('printing', $process->start());
    }

    /** @return list<Envelope> the waiting jobs, now in the hands of a worker the queue does not hear of again */
    private function takeJobs(): array
    {
        $jobs = array_values([...$this->queue->get(10_000)]);
        array_walk($jobs, $this->queue->ack(...));

        return $jobs;
    }

    /**
     * What the queue does with the job of a dead worker after an hour.
     *
     * @param list<Envelope> $jobs
     */
    private function handOutAgain(array $jobs): void
    {
        foreach ($jobs as $job) {
            $this->queue->send($job->withoutAll(TransportMessageIdStamp::class));
        }
    }

    /** How many jobs ended without a receipt for this reason. */
    private function skippedJobs(string $reason = 'no longer open'): int
    {
        return \count(array_filter(
            $this->logger->recordsOfLevel('info'),
            static fn (array $record) => str_contains($record['message'], $reason) && '10001' === $record['context']['orderNumber'],
        ));
    }

    /** The locks run on the real clock of the database, so time passes by moving their end. */
    private function ageLocks(int $seconds): void
    {
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE lock_keys SET key_expiration = key_expiration - :seconds', ['seconds' => $seconds]);
    }

    /** Time passes for everything: the clock, the locks, and the waiting jobs, whose stamp knows when they were queued. */
    private function passTime(int $seconds): void
    {
        $this->clock->sleep($seconds);
        $this->ageLocks($seconds);
        $end = new \ReflectionProperty(Key::class, 'expiringTime');
        foreach ($this->queue->all() as $job) {
            $key = $job->last(DeduplicateStamp::class)?->getKey();
            null === $key || $end->setValue($key, $end->getValue($key) - $seconds);
        }
    }

    /** Boots the container anew, as after a restart. Only the database is kept. */
    private function startPrintService(string $printerDsn): void
    {
        $_SERVER['PRINTER_DSN'] = $_ENV['PRINTER_DSN'] = $printerDsn;
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = static::getContainer();
        $container->set('clock', $this->clock);
        $container->set('logger', $this->logger);
        $container->set(Client::class, $this->shopware);
        $this->queue = $container->get('messenger.transport.async');
    }

    /** A poll and the work it queued, as many times as asked, 10 seconds apart. */
    private function tick(int $times = 1): void
    {
        for ($i = 0; $i < $times; ++$i) {
            0 === $i || $this->clock->sleep(10);
            $this->poll();
            $this->work();
        }
    }

    private function poll(): void
    {
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new PrintOpenOrdersCommand(true));
    }

    private function failingPoll(): void
    {
        try {
            $this->poll();
        } catch (\Throwable $e) {
            self::assertStringContainsString('Shopware down', $e->getMessage());

            return;
        }
        self::fail('the poll was expected to fail');
    }

    /** Runs the print worker until nothing is due in the queue. */
    private function work(): void
    {
        $container = static::getContainer();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($container->get('messenger.retry.send_failed_message_for_retry_listener'));
        $dispatcher->addSubscriber($container->get('messenger.failure.release_deduplication_lock_on_failure_listener'));
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });
        new Worker(['async' => $this->queue], $container->get(MessageBusInterface::class), $dispatcher, null, null, $this->clock)->run(['sleep' => 0]);
    }

    /** @return list<string> the order numbers of the jobs that wait in the queue */
    private function queued(): array
    {
        return array_map(static fn ($envelope) => $envelope->getMessage()->orderNumber, $this->queue->get(10_000));
    }

    /** @return list<string> the order number of every receipt the printer got since the last call */
    private function printed(string $pattern = '/Bestellnummer: (\w+)/'): array
    {
        $numbers = [];
        while ($connection = @stream_socket_accept($this->printer, 0)) {
            preg_match($pattern, (string) stream_get_contents($connection), $m);
            $numbers[] = $m[1] ?? 'unreadable receipt';
            fclose($connection);
        }

        return $numbers;
    }

    /** @return list<array{level: string, message: string, context: array}> */
    private function unreadableWarnings(): array
    {
        return array_values(array_filter(
            $this->logger->recordsOfLevel('warning'),
            static fn (array $record) => str_contains($record['message'], 'shopbite_print_at'),
        ));
    }

    private function addWaitingOrders(int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->shopware->add((string) (20000 + $i), [self::FIELD => '2027-01-09T17:00:00+01:00']);
        }
    }

    private function switchPrinterOff(): void
    {
        if (null !== $this->printer) {
            fclose($this->printer);
            $this->printer = null;
        }
    }

    private function cleanReceipts(): void
    {
        is_dir(self::RECEIPT_DIR) || mkdir(self::RECEIPT_DIR, 0777, true);
        array_map('unlink', glob(self::RECEIPT_DIR.'*') ?: []);
    }
}
