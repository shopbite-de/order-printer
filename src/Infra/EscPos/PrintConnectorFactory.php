<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\EscPos;

use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\PrintConnectors\PrintConnector;
use Veliu\OrderPrinter\Domain\Service\PrinterUnreachable;

/**
 * Builds the printer connector from a DSN, see PrinterDsn for the supported schemes.
 *
 * @psalm-api
 */
final readonly class PrintConnectorFactory
{
    public const int DEFAULT_PORT = PrinterDsn::DEFAULT_PORT;
    public const int DEFAULT_CONNECT_TIMEOUT = 5;

    /**
     * All in seconds and for tcp://, see CheckedNetworkPrintConnector.
     *
     * @psalm-param positive-int $connectTimeout
     * @psalm-param positive-int $writeTimeout
     */
    public function __construct(
        private int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        private int $writeTimeout = 60,
        private float $patience = 1.0,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the DSN is malformed or uses an unsupported scheme
     * @throws PrinterUnreachable        when a tcp:// host cannot be reached within the timeout. A connection that
     *                                   breaks later is another failure: the connector throws a RuntimeException
     */
    public function create(string $dsn): PrintConnector
    {
        $printer = PrinterDsn::parse($dsn);

        if (PrinterScheme::Dummy === $printer->scheme) {
            return new DummyPrintConnector();
        }

        if (PrinterScheme::File === $printer->scheme) {
            return new CheckedFilePrintConnector($printer->path ?? throw new \LogicException('file:// DSN without path'), $dsn);
        }

        try {
            return new CheckedNetworkPrintConnector(
                $printer->host ?? throw new \LogicException('tcp:// DSN without host'),
                $printer->port,
                $dsn,
                $this->connectTimeout,
                $this->writeTimeout,
                $this->patience,
            );
        } catch (\Exception $e) {
            throw new PrinterUnreachable(sprintf('Cannot connect to printer "%s": %s', $dsn, $e->getMessage()), 0, $e);
        }
    }
}
