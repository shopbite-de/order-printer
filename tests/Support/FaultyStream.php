<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Support;

/** faulty://partial takes ten bytes, faulty://close takes everything and fails at the end, others are healthy. */
final class FaultyStream
{
    /** @var resource|null set by PHP */
    public $context;
    private string $fault = '';
    private int $room = \PHP_INT_MAX;

    public function stream_open(string $path): bool
    {
        $this->fault = substr($path, \strlen('faulty://'));
        $this->room = 'partial' === $this->fault ? 10 : \PHP_INT_MAX;

        return true;
    }

    public function stream_write(string $data): int
    {
        $taken = min(\strlen($data), $this->room);
        $this->room -= $taken;

        return $taken;
    }

    public function stream_flush(): bool
    {
        return 'close' !== $this->fault;
    }

    public function stream_close(): void
    {
    }
}
