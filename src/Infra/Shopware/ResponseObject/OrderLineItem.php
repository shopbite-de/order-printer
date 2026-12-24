<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\Shopware\ResponseObject;

use Psl\Type\TypeInterface;
use Veliu\OrderPrinter\Domain\Receipt\ReceiptPositionPrintTypeEnum;
use Veliu\OrderPrinter\Domain\Receipt\ReceiptText;

use function Psl\Type\array_key;
use function Psl\Type\dict;
use function Psl\Type\float;
use function Psl\Type\int;
use function Psl\Type\mixed;
use function Psl\Type\non_empty_string;
use function Psl\Type\nullable;
use function Psl\Type\optional;
use function Psl\Type\shape;
use function Psl\Type\string;
use function Psl\Type\union;

/**
 * Any line Shopware can store: a dish, a promotion, a credit, a custom line or the type of another plugin.
 * Only what every line has is required, because a line that is refused keeps the whole order from being printed.
 * Label and product number are cleaned of printer control characters (ReceiptText).
 */
final readonly class OrderLineItem
{
    /**
     * @psalm-param non-empty-string $id
     * @psalm-param non-empty-string|null $parentId
     * @psalm-param non-empty-string $label
     * @psalm-param non-empty-string|null $productNumber
     */
    public function __construct(
        public string $id,
        public ?string $parentId,
        public string $label,
        public int $quantity,
        public float $totalPrice,
        public ?string $type,
        public ?string $productNumber,
        public ?ReceiptPositionPrintTypeEnum $printType,
    ) {
    }

    public static function fromArray(array $array): self
    {
        $data = self::arrayShape()->coerce($array);
        $payload = $data['payload'] ?? [];
        $productNumber = ReceiptText::nullableLine(self::text($payload['productNumber'] ?? null));

        return new self(
            $data['id'],
            $data['parentId'] ?? null,
            ReceiptText::nullableLine($data['label'] ?? null) ?? $productNumber ?? '-',
            $data['quantity'],
            (float) $data['totalPrice'],
            $data['type'] ?? null,
            $productNumber,
            ReceiptPositionPrintTypeEnum::tryFrom(self::text($payload['shopbite_receipt_print_type'] ?? null) ?? '')
        );
    }

    /** A promotion (0.00 when it lowers the shipping costs) or any other line that takes money off. */
    public function isDiscount(): bool
    {
        return 'promotion' === $this->type || $this->totalPrice < 0;
    }

    private static function text(mixed $value): ?string
    {
        return \is_string($value) || \is_int($value) ? (string) $value : null;
    }

    public static function arrayShape(): TypeInterface
    {
        return shape([
            'id' => non_empty_string(),
            'parentId' => nullable(non_empty_string()),
            'label' => optional(nullable(string())),
            'quantity' => int(),
            'totalPrice' => union(float(), int()),
            'type' => optional(nullable(string())),
            'payload' => optional(nullable(dict(array_key(), mixed()))),
        ], allowUnknownFields: true);
    }
}
