<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Support;

/** A network printer that runs next to the test, so it can go away while the test sends. Behaviours: printer.php. */
final class FakePrinter
{
    private const string CUT = "\x1dVB\x03";

    public readonly string $dsn;
    /** @var resource */
    private $process;
    /** @var resource */
    private $output;

    /** @param list<string> $behaviours one per connection, the last one for all that follow */
    public function __construct(array $behaviours, string $address = 'tcp://127.0.0.1:0')
    {
        $process = proc_open([\PHP_BINARY, __DIR__.'/printer.php', $address, ...$behaviours], [1 => ['pipe', 'w']], $pipes);
        $this->process = $process ?: throw new \RuntimeException('The fake printer does not start.');
        $this->output = $pipes[1];
        $this->dsn = 'tcp://'.trim((string) fgets($this->output));
    }

    /** What came out of the printer for the next connection. Waits for it. */
    public function paper(): string
    {
        return (string) base64_decode(trim((string) fgets($this->output)), true);
    }

    /** @return list<string> one entry per connection so far: the order number of a whole receipt, or "torn" */
    public function receipts(float $wait = 0.3): array
    {
        $receipts = [];
        while (true) {
            $read = [$this->output];
            $write = $except = null;
            if (!stream_select($read, $write, $except, 0, (int) ($wait * 1e6))) {
                return $receipts;
            }
            // one by one: a line that waits in the buffer of PHP is seen by select, too
            $paper = $this->paper();
            preg_match('/Bestellnummer: (\w+)/', $paper, $m);
            $receipts[] = str_ends_with($paper, self::CUT) ? $m[1] ?? 'unreadable' : 'torn';
        }
    }

    public function stop(): void
    {
        proc_terminate($this->process, 9);
        proc_close($this->process);
    }
}
