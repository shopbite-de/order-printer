<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Infra\Shopware;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Veliu\OrderPrinter\Domain\Address\Address;
use Veliu\OrderPrinter\Domain\Api\ClientInterface;
use Veliu\OrderPrinter\Domain\Order\Exception\OrderNotFound;
use Veliu\OrderPrinter\Domain\Order\Moment;
use Veliu\OrderPrinter\Domain\Order\OpenOrder;
use Veliu\OrderPrinter\Domain\Order\Order;
use Veliu\OrderPrinter\Domain\Order\OrderItem;
use Veliu\OrderPrinter\Domain\Order\OrderRepositoryInterface;
use Veliu\OrderPrinter\Domain\Order\ReprintRequest;
use Veliu\OrderPrinter\Domain\Receipt\ReceiptPositionPrintTypeEnum;
use Veliu\OrderPrinter\Infra\Shopware\Api\Order\FindOrderNumbersRequest;
use Veliu\OrderPrinter\Infra\Shopware\Api\Order\FindOrderNumbersResponse;
use Veliu\OrderPrinter\Infra\Shopware\Api\Order\FindReprintRequestsRequest;
use Veliu\OrderPrinter\Infra\Shopware\Api\Order\FindReprintRequestsResponse;
use Veliu\OrderPrinter\Infra\Shopware\Api\Order\MarkPrintedRequest;
use Veliu\OrderPrinter\Infra\Shopware\Api\Order\UpdateOrderStateRequest;
use Veliu\OrderPrinter\Infra\Shopware\Api\OrderDelivery\FindDeliveriesRequest;
use Veliu\OrderPrinter\Infra\Shopware\Api\OrderDelivery\FindDeliveriesResponse;
use Veliu\OrderPrinter\Infra\Shopware\ResponseObject\OrderDelivery;
use Veliu\OrderPrinter\Infra\Shopware\ResponseObject\OrderLineItem;

/** @psalm-api  */
final readonly class OrderRepository implements OrderRepositoryInterface
{
    /** An unreadable print time is logged once per order and value, not by every poll. */
    private const float UNREADABLE_LOCK_TTL = 30 * 86400.0;

    /** Seconds the poll may need from finding an order due to the lock that tells when it was queued. */
    private const int QUEUING_GRACE = 60;

    public function __construct(
        private ClientInterface $client,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
        private ?LockFactory $lockFactory = null,
    ) {
    }

    #[\Override]
    public function findReprintRequests(): array
    {
        $since = $this->clock->now()->sub(new \DateInterval(ReprintRequest::WINDOW));

        return FindReprintRequestsResponse::fromResponse(
            $this->client->request(new FindReprintRequestsRequest($since))
        )->requests;
    }

    #[\Override]
    public function markPrinted(Order $order): void
    {
        $this->client->request(new MarkPrintedRequest($order->identifier, $this->clock->now()));
    }

    #[\Override]
    public function markInProgress(Order $order): void
    {
        $this->client->request(new UpdateOrderStateRequest($order->identifier, OrderStateEnum::PROCESS));
    }

    #[\Override]
    public function getByOrderNumber(string $number, ?string $requestedAt = null, ?float $queuedFor = null): Order
    {
        // before the request: $queuedFor ends here, and Shopware may take its time to answer
        $queuedAt = null === $queuedFor ? null : $this->clock->now()->sub(new \DateInterval('PT'.(max(0, (int) ceil($queuedFor)) + self::QUEUING_GRACE).'S'));

        $response = FindDeliveriesResponse::fromResponse(
            $this->client->request(new FindDeliveriesRequest(orderNumber: $number))
        );
        $now = $this->clock->now();

        if (!$delivery = $response->first($now, $requestedAt, $queuedAt)) {
            throw new OrderNotFound($number);
        }
        if (1 < $count = $response->countOrders()) {
            $this->logger->warning('Order number {orderNumber} is used by {count} orders, taking the one with the id {id}.', [
                'orderNumber' => $number,
                'count' => $count,
                'id' => $delivery->order->id,
            ]);
        }

        return self::transform($delivery, $delivery->order->isWaiting($now, $queuedAt));
    }

    #[\Override]
    public function findNewNumbers(): iterable
    {
        // All pages, so waiting orders cannot push a due one out of the search. Each page is handed on
        // before the next one is fetched: a page that fails does not hold back the orders before it.
        $after = null;
        do {
            $page = FindOrderNumbersResponse::fromResponse(
                $this->client->request(new FindOrderNumbersRequest(OrderStateEnum::OPEN, $after))
            );
            foreach ($page->orders as $order) {
                if ($order->isDue($this->clock->now())) {
                    yield $order->number;
                }
                if ($order->hasUnreadablePrintAt()) {
                    $this->warnOnce($order);
                }
            }
            $after = $page->next;
            if ($page->isFull && null === $after) {
                $this->logger->error('Shopware returned open orders without autoIncrement: only the oldest {count} are read, later ones may not print.', [
                    'count' => \count($page->orders),
                ]);
            }
        } while (null !== $after);
    }

    /** Called after the order was handed on, and never throws: a log line must not cost a receipt. */
    private function warnOnce(OpenOrder $order): void
    {
        try {
            $value = mb_strimwidth((string) json_encode($order->printAt, \JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 100, '...');
            $first = $this->lockFactory?->createLock(
                'unreadable-print-at-'.md5($order->number.$value),
                self::UNREADABLE_LOCK_TTL,
                autoRelease: false,
            )->acquire() ?? true;
            if ($first) {
                $this->logger->warning('Order {orderNumber} is printed at once: shopbite_print_at cannot be read: {value}', [
                    'orderNumber' => $order->number,
                    'value' => $value,
                ]);
            }
        } catch (\Throwable) {
        }
    }

    public static function transform(OrderDelivery $orderDelivery, bool $isWaiting = false): Order
    {
        $containerLineItems = array_values(array_filter($orderDelivery->order->lineItems, static fn (OrderLineItem $lineItem) => null === $lineItem->parentId));

        $address = new Address(
            sprintf(
                '%s %s',
                $orderDelivery->shippingOrderAddress->firstName,
                $orderDelivery->shippingOrderAddress->lastName
            ),
            $orderDelivery->shippingOrderAddress->street,
            $orderDelivery->shippingOrderAddress->city,
            $orderDelivery->shippingOrderAddress->phoneNumber,
            $orderDelivery->shippingOrderAddress->additionalAddressLine1,
        );

        return new Order(
            $orderDelivery->order->id,
            $orderDelivery->order->orderNumber,
            $orderDelivery->order->customerComment,
            number_format($orderDelivery->order->amountTotal, 2, ',', ''),
            number_format($orderDelivery->shippingCosts->totalPrice, 2, ',', ''),
            $address,
            array_map(fn (OrderLineItem $item) => self::transformItem($item), $containerLineItems),
            OrderStateEnum::OPEN === $orderDelivery->order->stateMachineState->technicalName,
            $orderDelivery->shippingMethod->name,
            $orderDelivery->order->createdAt,
            $orderDelivery->shippingMethod->isPickup,
            $orderDelivery->order->wishedAt,
            $orderDelivery->order->printRequestedAt,
            $isWaiting,
            Moment::parse($orderDelivery->order->printAt),
        );
    }

    private static function transformItem(OrderLineItem $item): OrderItem
    {
        return new OrderItem(
            $item->productNumber,
            $item->label,
            number_format($item->totalPrice, 2, ',', ''),
            $item->quantity,
            $item->printType ?? ReceiptPositionPrintTypeEnum::LABEL,
            $item->isDiscount(),
        );
    }
}
