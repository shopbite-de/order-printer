<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\EscPos;

use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;

/**
 * A network printer or gateway that throws when it goes away before it got the whole receipt.
 *
 * The network takes a receipt in a millisecond, long before the other side can say that it is gone: a write into a
 * connection the printer has closed succeeds, only one after its answer (a reset) fails. So the last write, the cut,
 * is held back for a moment. If it fails, the receipt cannot be complete. That needs no answer from the printer, and
 * whatever a healthy one does after the last byte cannot make its receipt a failure.
 *
 * Do not take these as a failure, or the same receipt prints again and again:
 * - an end of the stream while reading: a printer may close its sending direction at any time;
 * - a reset after the last byte: some printers hang up like that;
 * - silence: many printers never answer, and never close.
 *
 * What stays unknown: data the network has taken but the printer never got, e.g. when its cable is pulled.
 */
final class CheckedNetworkPrintConnector extends NetworkPrintConnector
{
    use WritesCompletely;

    /** The write that waits for the next one, or for the end. */
    private string $last = '';

    /**
     * @param int   $writeTimeout seconds a write may be stuck because the printer takes nothing
     * @param float $patience     seconds to wait for a sign that the other side is gone before the last write, and
     *                            at most for it to close after that
     *
     * @psalm-param positive-int $connectTimeout
     * @psalm-param positive-int $writeTimeout
     */
    public function __construct(
        string $host,
        int $port,
        private readonly string $dsn,
        int $connectTimeout,
        int $writeTimeout,
        private readonly float $patience,
    ) {
        parent::__construct($host, $port, $connectTimeout);
        if (false !== $this->fp) {
            stream_set_timeout($this->fp, $writeTimeout);
        }
    }

    #[\Override]
    public function write(string $data): void
    {
        $this->send($this->last);
        $this->last = $data;
    }

    /** After a write that failed there is nothing left to do, write() has thrown already. */
    #[\Override]
    public function finalize(): void
    {
        if (false === $this->fp) {
            return;
        }

        if ('' !== $this->last) {
            if ($this->waitUntilItCloses()) {
                // Gone, or it only never sends. A closed connection answers the next bytes with a reset, one that
                // still reads does not. So the very last byte waits for that answer.
                $this->send(substr($this->last, 0, -1));
                $this->last = substr($this->last, -1);
                $this->pause();
            }
            $this->send($this->last);
        }
        $this->hangUp();
    }

    /**
     * The receipt is out, so nothing here may fail. Says "that was all" and reads until the other side closes too:
     * closing with unread answers would throw away what is still on its way, and a gateway that is not done with
     * the printer yet turns the next receipt away.
     */
    private function hangUp(): void
    {
        $fp = $this->fp;
        self::attempt(static fn () => stream_socket_shutdown($fp, \STREAM_SHUT_WR));
        $this->waitUntilItCloses();
        $this->fp = false;
        self::attempt(static fn () => fclose($fp));
    }

    /** Reads and drops what the printer sends. False when it is still there after the patience. */
    private function waitUntilItCloses(): bool
    {
        $fp = $this->fp;
        $end = hrtime(true) + (int) ($this->patience * 1e9);

        return self::attempt(static function () use ($fp, $end): bool {
            while (($left = $end - hrtime(true)) > 0) {
                $read = [$fp];
                $write = $except = null;
                // a signal ends stream_select() early, with false
                if (stream_select($read, $write, $except, 0, intdiv($left, 1000) + 1) && \in_array(fread($fp, 8192), ['', false], true)) {
                    return true;
                }
            }

            return false;
        })[0];
    }

    private function pause(): void
    {
        $end = hrtime(true) + (int) ($this->patience * 1e9);
        // a signal ends usleep() early
        while (($left = $end - hrtime(true)) > 0) {
            usleep(intdiv($left, 1000) + 1);
        }
    }
}
