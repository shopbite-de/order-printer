<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Unit\Infra\EscPos;

use Mike42\Escpos\Printer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Veliu\OrderPrinter\Domain\Service\PrinterUnreachable;
use Veliu\OrderPrinter\Infra\EscPos\PrintConnectorFactory;
use Veliu\OrderPrinter\Tests\Support\FakePrinter;
use Veliu\OrderPrinter\Tests\Support\FaultyStream;

/** What the connectors take as sent, over real sockets and files. */
final class BrokenConnectionTest extends TestCase
{
    private ?FakePrinter $printer = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->printer?->stop();
    }

    #[DataProvider('healthyPrinters')]
    public function testAHealthyPrinterGetsTheWholeReceiptWithoutAFailure(string $behaviour): void
    {
        $this->printer = new FakePrinter([$behaviour]);

        self::print(new PrintConnectorFactory(), $this->printer->dsn);

        self::assertSame(self::receipt(), $this->printer->paper());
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
        yield 'closes its sending direction at once' => ['never sends'];
    }

    #[DataProvider('brokenPrinters')]
    public function testAConnectionThatBreaksIsAFailure(string $behaviour): void
    {
        $this->printer = new FakePrinter([$behaviour]);

        try {
            self::print(new PrintConnectorFactory(), $this->printer->dsn);
            self::fail('A torn receipt counts as printed.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString(sprintf('not sent completely to printer "%s": ', $this->printer->dsn), $e->getMessage());
            self::assertNotInstanceOf(PrinterUnreachable::class, $e, 'quiet for an order of a later day');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function brokenPrinters(): iterable
    {
        yield 'midway' => ['breaks'];
        yield 'midway, after the app has written all it had' => ['breaks late'];
        yield 'before the cut, everything else was read' => ['takes everything but the cut'];
        yield 'before the first byte' => ['hangs up at once'];
    }

    public function testAPrinterThatTakesNothingAnyMoreIsAFailure(): void
    {
        $this->printer = new FakePrinter(['stuck']);
        $connector = new PrintConnectorFactory(writeTimeout: 1, patience: 0.1)->create($this->printer->dsn);
        $start = microtime(true);

        try {
            // more than the buffers of both sides hold
            for ($i = 0; $i < 40; ++$i) {
                $connector->write(str_repeat('x', 1024 * 1024));
            }
            self::fail('Data that nobody took counts as sent.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not sent completely', $e->getMessage());
        } finally {
            $connector->finalize();
        }
        self::assertLessThan(10.0, microtime(true) - $start);
    }

    #[DataProvider('faultyFiles')]
    public function testAFileThatDoesNotTakeEverythingIsAFailure(string $path): void
    {
        \in_array('faulty', stream_get_wrappers(), true) || stream_wrapper_register('faulty', FaultyStream::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(sprintf('not sent completely to printer "file://%s": ', $path));

        self::print(new PrintConnectorFactory(), 'file://'.$path);
    }

    /** @return iterable<string, array{string}> */
    public static function faultyFiles(): iterable
    {
        yield 'write fails' => ['/dev/full'];
        yield 'write takes a part' => ['faulty://partial'];
        yield 'closing fails' => ['faulty://close'];
    }

    #[DataProvider('healthyFiles')]
    public function testAHealthyFileIsNoFailure(string $path): void
    {
        self::print(new PrintConnectorFactory(), 'file://'.$path);

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string}> */
    public static function healthyFiles(): iterable
    {
        yield 'device' => ['/dev/null'];
        yield 'memory' => ['php://memory'];
        yield 'takes everything' => ['faulty://healthy'];
    }

    private static function print(PrintConnectorFactory $factory, string $dsn): void
    {
        $printer = new Printer($factory->create($dsn));
        try {
            $printer->text(str_repeat("1x Pizza Salami 12,00\n", 40));
            $printer->cut(Printer::CUT_PARTIAL);
        } finally {
            $printer->close();
        }
    }

    private static function receipt(): string
    {
        return "\x1b@".str_repeat("1x Pizza Salami 12,00\n", 40)."\x1dVB\x03";
    }
}
