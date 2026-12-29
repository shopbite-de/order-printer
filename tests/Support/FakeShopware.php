<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Support;

use Veliu\OrderPrinter\Domain\Api\ApiResponse;
use Veliu\OrderPrinter\Domain\Api\ApiResponseInterface;
use Veliu\OrderPrinter\Domain\Api\ClientInterface;
use Veliu\OrderPrinter\Domain\Api\CustomEncoderInterface;
use Veliu\OrderPrinter\Domain\Api\RequestInterface;

/**
 * The part of the Admin API the printer uses, over orders held in memory: filters, sorting, includes and
 * the page limit of the order search answer like Shopware 6.7 does (default and highest limit 500).
 */
final class FakeShopware implements ClientInterface
{
    private const int MAX_LIMIT = 500;

    /** @var array<string, array<string, mixed>> by key, which is the order number unless orders share one */
    private array $orders = [];

    /** @var (\Closure(RequestInterface): void)|null called before every request, may throw */
    public ?\Closure $before = null;

    /** @var (\Closure(RequestInterface): void)|null called when Shopware has done its part and the answer is on its way, may throw */
    public ?\Closure $after = null;

    /** Leaves autoIncrement out of every answer, which no Shopware version does so far. */
    public bool $withoutAutoIncrement = false;

    /** @var list<string> keys of orders without a delivery: the poll finds them, the search for their delivery does not */
    public array $withoutDelivery = [];

    /**
     * @param array<string, mixed>|null $customFields
     * @param string|null               $key          names the order in every other method; needed when the number is taken
     */
    public function add(string $number, ?array $customFields = null, string $createdAt = '2027-01-01T11:00:00.000+00:00', ?string $key = null): void
    {
        $key ??= $number;
        $this->orders[$key] = [
            'id' => 'id-'.$key,
            'autoIncrement' => \count($this->orders) + 1,
            'orderNumber' => $number,
            'amountTotal' => 12,
            'customerComment' => 'Wunschlieferzeit: 18:30',
            'createdAt' => $createdAt,
            'customFields' => $customFields,
            'stateMachineState' => ['technicalName' => 'open'],
            'lineItems' => [['id' => 'l', 'parentId' => null, 'type' => 'container', 'label' => 'Pizza Salami', 'quantity' => 1, 'totalPrice' => 12, 'payload' => ['productNumber' => '26']]],
        ];
    }

    public function setField(string $key, string $field, mixed $value): void
    {
        $this->orders[$key]['customFields'][$field] = $value;
    }

    public function field(string $key, string $field): mixed
    {
        return $this->orders[$key]['customFields'][$field] ?? null;
    }

    public function removeField(string $key, string $field): void
    {
        unset($this->orders[$key]['customFields'][$field]);
    }

    public function setState(string $key, string $state): void
    {
        $this->orders[$key]['stateMachineState']['technicalName'] = $state;
    }

    public function delete(string $key): void
    {
        unset($this->orders[$key]);
    }

    public function state(string $key): string
    {
        return $this->orders[$key]['stateMachineState']['technicalName'];
    }

    #[\Override]
    public function getApiHost(): string
    {
        return 'http://shopware';
    }

    #[\Override]
    public function request(RequestInterface $request, ?CustomEncoderInterface $customEncoder = null): ApiResponseInterface
    {
        if (null !== $this->before) {
            ($this->before)($request);
        }
        $answer = $this->handle($request);
        if (null !== $this->after) {
            ($this->after)($request);
        }

        return $answer;
    }

    private function handle(RequestInterface $request): ApiResponseInterface
    {
        $body = $request->getBody() ?? [];
        $uri = $request->getUri();
        if ('/api/search/order' === $uri) {
            return self::answer($this->searchOrders($body));
        }
        if ('/api/search/order-delivery' === $uri) {
            return self::answer($this->searchDeliveries($body));
        }
        if (preg_match('#^/api/_action/order/id-(\w+)/state/process$#', $uri, $m)) {
            $this->setState($m[1], 'in_progress');

            return new ApiResponse(200, []);
        }
        if ('PATCH' === $request->getMethod() && preg_match('#^/api/order/id-(\w+)$#', $uri, $m)) {
            $this->orders[$m[1]]['customFields'] = array_merge($this->orders[$m[1]]['customFields'] ?? [], $body['customFields']);

            return new ApiResponse(204, []);
        }

        throw new \LogicException('Unexpected request '.$uri);
    }

    /** @return list<array<string, mixed>> */
    private function searchOrders(array $body): array
    {
        $limit = $body['limit'] ?? self::MAX_LIMIT;
        if ($limit > self::MAX_LIMIT) {
            throw new \LogicException('The limit is above max_limit, Shopware answers 400.');
        }
        $orders = array_values(array_filter($this->orders, fn (array $order) => array_all(
            $body['filter'] ?? [],
            fn (array $filter) => self::matches($order, $filter),
        )));
        foreach ($body['sort'] ?? [] as $sort) {
            usort($orders, static fn (array $a, array $b) => ('DESC' === $sort['order'] ? -1 : 1) * ($a[$sort['field']] <=> $b[$sort['field']]));
        }

        return array_map(
            fn (array $order) => array_diff_key(
                self::project($order, $body, $body['associations'] ?? []),
                $this->withoutAutoIncrement ? ['autoIncrement' => null] : [],
            ),
            \array_slice($orders, 0, $limit),
        );
    }

    /** @return list<array<string, mixed>> */
    private function searchDeliveries(array $body): array
    {
        $orders = array_filter($this->orders, fn (array $order, string|int $key) => $order['orderNumber'] === $body['filter'][0]['value'] && !\in_array((string) $key, $this->withoutDelivery, true), \ARRAY_FILTER_USE_BOTH);

        return array_values(array_map(static fn (array $order) => [
            'shippingMethod' => ['name' => 'Lieferung'],
            'shippingCosts' => ['totalPrice' => 0],
            'shippingOrderAddress' => ['firstName' => 'Max', 'lastName' => 'Muster', 'street' => 'Hauptstr. 1', 'city' => 'Musterstadt', 'phoneNumber' => null, 'additionalAddressLine1' => null],
            'order' => self::project($order, $body, $body['associations']['order']['associations']),
        ], $orders));
    }

    private static function matches(array $order, array $filter): bool
    {
        [$field, $sub] = explode('.', $filter['field']) + [1 => null];
        $value = null === $sub ? $order[$field] : $order[$field][$sub] ?? null;

        return match ($filter['type']) {
            'equals' => $value === $filter['value'],
            // like SQL: no value, no match
            'range' => null !== $value && array_all($filter['parameters'], static fn (mixed $limit, string $operator) => match ($operator) {
                'gt' => $value > $limit,
                'gte' => $value >= $limit,
            }),
        };
    }

    /** Only what was asked for: `includes` for fields, `associations` for the state. */
    private static function project(array $order, array $body, array $associations): array
    {
        if (!isset($associations['stateMachineState'])) {
            unset($order['stateMachineState']);
        }

        return array_intersect_key($order, array_flip($body['includes']['order']));
    }

    /** Through JSON, as from the real API. */
    private static function answer(array $data): ApiResponse
    {
        return new ApiResponse(200, json_decode(json_encode(['total' => \count($data), 'data' => $data], \JSON_THROW_ON_ERROR), true));
    }
}
