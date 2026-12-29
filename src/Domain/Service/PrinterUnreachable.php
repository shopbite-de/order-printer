<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Service;

/** Nothing answers where the printer should be: switched off, unplugged, or the network to it is down. */
final class PrinterUnreachable extends \RuntimeException
{
}
