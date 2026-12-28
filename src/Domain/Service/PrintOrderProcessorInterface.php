<?php

namespace Veliu\OrderPrinter\Domain\Service;

use Veliu\OrderPrinter\Domain\Order\Order;

interface PrintOrderProcessorInterface
{
    /** @return bool whether a receipt came out; false for a dry run (dummy://) */
    public function __invoke(Order $order, bool $markInProgress): bool;
}
