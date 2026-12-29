<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\EscPos;

use Mike42\Escpos\PrintConnectors\FilePrintConnector;

/** A printer device or file that throws when it does not take the whole receipt. */
final class CheckedFilePrintConnector extends FilePrintConnector
{
    use WritesCompletely;

    public function __construct(string $path, private readonly string $dsn)
    {
        parent::__construct($path);
    }

    #[\Override]
    public function write(string $data): void
    {
        $this->send($data);
    }

    /** After a write that failed there is nothing left to do, write() has thrown already. */
    #[\Override]
    public function finalize(): void
    {
        if (false === $this->fp) {
            return;
        }

        $fp = $this->fp;
        [$flushed, $error] = self::attempt(static fn () => fflush($fp));
        if (!$flushed) {
            $this->abandon($error ?? 'closing it failed');
        }

        $this->fp = false;
        [$closed, $error] = self::attempt(static fn () => fclose($fp));
        if (!$closed) {
            $this->abandon($error ?? 'closing it failed');
        }
    }
}
