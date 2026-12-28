<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\Shopware\Api\Order;

use Psl\Type\TypeInterface;
use Veliu\OrderPrinter\Domain\Api\ApiResponseInterface;
use Veliu\OrderPrinter\Domain\Api\ResponseInterface;
use Veliu\OrderPrinter\Domain\Order\OpenOrder;

use function Psl\Type\mixed;
use function Psl\Type\non_empty_string;
use function Psl\Type\optional;
use function Psl\Type\shape;
use function Psl\Type\uint;
use function Psl\Type\vec;

/**
 * @implements ResponseInterface<FindOrderNumbersResponse>
 */
final readonly class FindOrderNumbersResponse implements ResponseInterface
{
    /**
     * @param OpenOrder[] $orders
     * @param int|null    $next   where the next page continues, null when this is the last one
     *
     * @psalm-param list<OpenOrder> $orders
     */
    public function __construct(
        public array $orders,
        public ?int $next = null,
    ) {
    }

    #[\Override]
    public static function fromResponse(ApiResponseInterface $response): self
    {
        return self::fromArray($response->getBody());
    }

    #[\Override]
    public static function fromArray(array $array): self
    {
        $data = self::type()->coerce($array);

        $orders = [];
        $last = null;
        foreach ($data['data'] as $order) {
            // One odd order must not stop the poll for all others, so its fields may be anything.
            $fields = \is_array($order['customFields'] ?? null) ? $order['customFields'] : [];
            $orders[] = new OpenOrder(
                $order['orderNumber'],
                $fields['shopbite_print_at'] ?? null,
                null !== FindReprintRequestsResponse::pendingRequest($fields),
            );
            $last = $order['autoIncrement'] ?? null;
        }

        return new self($orders, \count($orders) < FindOrderNumbersRequest::PAGE_SIZE ? null : $last);
    }

    #[\Override]
    public static function type(): TypeInterface
    {
        return shape([
            'total' => uint(),
            'data' => vec(shape([
                'orderNumber' => non_empty_string(),
                'autoIncrement' => optional(uint()),
                'customFields' => optional(mixed()),
            ], allowUnknownFields: true)),
        ], allowUnknownFields: true);
    }
}
