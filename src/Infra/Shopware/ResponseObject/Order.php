<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\Shopware\ResponseObject;

use Psl\Type\TypeInterface;
use Veliu\OrderPrinter\Domain\Order\Moment;
use Veliu\OrderPrinter\Domain\Receipt\ReceiptText;
use Veliu\OrderPrinter\Infra\Shopware\Api\Order\FindReprintRequestsResponse;

use function Psl\Type\array_key;
use function Psl\Type\dict;
use function Psl\Type\float;
use function Psl\Type\int;
use function Psl\Type\mixed;
use function Psl\Type\non_empty_string;
use function Psl\Type\non_empty_vec;
use function Psl\Type\nullable;
use function Psl\Type\optional;
use function Psl\Type\shape;
use function Psl\Type\string;
use function Psl\Type\union;

/** Order number and customer comment are cleaned of printer control characters (ReceiptText). */
final readonly class Order
{
    /**
     * @param OrderLineItem[] $lineItems
     *
     * @psalm-param non-empty-string $id
     * @psalm-param non-empty-string $orderNumber
     * @psalm-param non-empty-string|null $customerComment
     * @psalm-param non-empty-list<OrderLineItem> $lineItems
     * @psalm-param non-empty-string|null $printRequestedAt
     */
    public function __construct(
        public string $id,
        public string $orderNumber,
        public ?string $customerComment,
        public float $amountTotal,
        public array $lineItems,
        public StateMachineState $stateMachineState,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $wishedAt = null,
        public ?string $printRequestedAt = null,
        public ?\DateTimeImmutable $printAt = null,
    ) {
    }

    public static function fromArray(array $array): self
    {
        $data = self::arrayShape()->coerce($array);
        // custom fields may hold anything; a value nobody can read must not stop the receipt
        $customFields = \is_array($data['customFields'] ?? null) ? $data['customFields'] : [];

        return new self(
            $data['id'],
            ReceiptText::nonEmptyLine($data['orderNumber']),
            ReceiptText::nullableText($data['customerComment'] ?? null),
            (float) $data['amountTotal'],
            array_map([OrderLineItem::class, 'fromArray'], $data['lineItems']),
            StateMachineState::fromArray($data['stateMachineState']),
            new \DateTimeImmutable($data['createdAt']),
            Moment::parse($customFields['shopbite_wished_at'] ?? null),
            FindReprintRequestsResponse::pendingRequest($customFields),
            Moment::parse($customFields['shopbite_print_at'] ?? null),
        );
    }

    public static function arrayShape(): TypeInterface
    {
        return shape([
            'id' => non_empty_string(),
            'orderNumber' => non_empty_string(),
            'customerComment' => optional(nullable(string())),
            'amountTotal' => union(float(), int()),
            'lineItems' => non_empty_vec(dict(array_key(), mixed())),
            'stateMachineState' => dict(array_key(), mixed()),
            'customFields' => optional(mixed()),
        ], allowUnknownFields: true);
    }
}
