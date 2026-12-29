<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\EscPos;

/**
 * For the connectors of escpos-php: they ignore what fwrite() returns, so a receipt the printer never got looked
 * like a printed one. Here a write that fails, or takes only a part, throws.
 *
 * @property false|resource $fp of FilePrintConnector
 */
trait WritesCompletely
{
    /** @throws \RuntimeException when not every byte was taken; the stream is closed then */
    private function send(string $data): void
    {
        if (false === $this->fp) {
            throw new \RuntimeException('The connection to the printer is closed, cannot send output.');
        }
        if ('' === $data) {
            return;
        }

        $fp = $this->fp;
        [$written, $error] = self::attempt(static fn () => fwrite($fp, $data));
        if (\strlen($data) !== $written) {
            $this->abandon($error ?? sprintf('only %d of %d bytes were taken', (int) $written, \strlen($data)));
        }
    }

    /** Closes the stream and throws, so the order is not taken as printed. */
    private function abandon(string $reason): never
    {
        if (false !== $this->fp) {
            $fp = $this->fp;
            $this->fp = false;
            self::attempt(static fn () => fclose($fp));
        }

        throw new \RuntimeException(sprintf('The receipt was not sent completely to printer "%s": %s', $this->dsn, $reason));
    }

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return array{T, ?string} what the call returned, and the warning it raised
     */
    private static function attempt(\Closure $call): array
    {
        $error = null;
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error ??= $message;

            return true;
        });
        try {
            return [$call(), $error];
        } finally {
            restore_error_handler();
        }
    }
}
