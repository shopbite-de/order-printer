<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Tests\Unit\Infra\Shopware\Api\Order;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Veliu\OrderPrinter\Infra\Shopware\Api\Order\FindOrderNumbersResponse;

#[CoversClass(FindOrderNumbersResponse::class)]
final class FindOrderNumbersResponseTest extends TestCase
{
    #[DataProvider('positions')]
    public function testWhereTheNextPageContinues(mixed $autoIncrement, ?int $next): void
    {
        $page = array_fill(0, 50, ['orderNumber' => '10001', 'autoIncrement' => $autoIncrement]);

        self::assertSame($next, FindOrderNumbersResponse::fromArray(['total' => 50, 'data' => $page])->next);
    }

    /** @return iterable<string, array{mixed, int|null}> */
    public static function positions(): iterable
    {
        yield 'number' => [4711, 4711];
        yield 'number as a string' => ['4711', 4711];
        yield 'null' => [null, null];
        yield 'text' => ['abc', null];
        yield 'list' => [[4711], null];
    }
}
