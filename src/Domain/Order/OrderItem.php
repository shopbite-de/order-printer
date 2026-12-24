<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Order;

use Veliu\OrderPrinter\Domain\Receipt\ReceiptPositionPrintTypeEnum;

final readonly class OrderItem
{
    public function __construct(
        public ?string $productNumber,
        public string $label,
        public string $price,
        public int $quantity,
        public ReceiptPositionPrintTypeEnum $receiptPositionPrintType,
        // printed below the dishes
        public bool $isDiscount = false,
    ) {
    }
}
