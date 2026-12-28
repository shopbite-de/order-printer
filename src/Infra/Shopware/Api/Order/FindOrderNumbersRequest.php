<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\Shopware\Api\Order;

use Veliu\OrderPrinter\Domain\Api\HasNoAdditionalHeadersTrait;
use Veliu\OrderPrinter\Domain\Api\IsPostTrait;
use Veliu\OrderPrinter\Domain\Api\RequestInterface;
use Veliu\OrderPrinter\Infra\Shopware\OrderStateEnum;

/**
 * One page of the orders in a state, oldest first, with the custom fields that decide when an order
 * is printed.
 *
 * The print time is deliberately no filter here. The DAL compares a custom field as text unless it is
 * defined as a date, so an offset or an unreadable value sorts wrong; and a negated range drops every
 * order without the field, which is every order for today.
 *
 * Pages continue after the last order seen (autoIncrement) instead of with a page number: orders leave
 * the state while the pages are read, and a page number would then skip others.
 */
final readonly class FindOrderNumbersRequest implements RequestInterface
{
    use IsPostTrait;
    use HasNoAdditionalHeadersTrait;

    public const int PAGE_SIZE = 50;

    public function __construct(
        public OrderStateEnum $state,
        public ?int $after = null,
    ) {
    }

    #[\Override]
    public function getUri(): string
    {
        return '/api/search/order';
    }

    #[\Override]
    public function getBody(): ?array
    {
        $body = [
            'limit' => self::PAGE_SIZE,
            'includes' => ['order' => ['orderNumber', 'autoIncrement', 'customFields']],
            'filter' => [
                [
                    'type' => 'equals',
                    'field' => 'stateMachineState.technicalName',
                    'value' => $this->state->value,
                ],
            ],
            'associations' => [
                'stateMachineState' => [],
            ],
            'sort' => [['field' => 'autoIncrement', 'order' => 'ASC']],
        ];

        if (null !== $this->after) {
            $body['filter'][] = [
                'type' => 'range',
                'field' => 'autoIncrement',
                'parameters' => ['gt' => $this->after],
            ];
        }

        return $body;
    }
}
