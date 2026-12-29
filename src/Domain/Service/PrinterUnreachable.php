<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Service;

/**
 * Nothing answers at the address of a network printer or gateway (tcp://): switched off, unplugged, or the network
 * to it is down. A local device (file://) that cannot be opened is another failure.
 */
final class PrinterUnreachable extends \RuntimeException
{
}
