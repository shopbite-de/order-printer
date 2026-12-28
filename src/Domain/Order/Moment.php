<?php

declare(strict_types=1);

namespace Veliu\OrderPrinter\Domain\Order;

/**
 * A point in time from a custom field of the order (shopbite_print_at, shopbite_wished_at): ISO 8601
 * with an offset. Strict on purpose: PHP also reads "tomorrow" or a time without an offset, and an
 * order with such a value would wait for a moment nobody meant.
 */
final readonly class Moment
{
    private const string PATTERN = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}(:?\d{2})?)$/D';

    /** @return \DateTimeImmutable|null null when the value cannot be read */
    public static function parse(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || 1 !== preg_match(self::PATTERN, $value)) {
            return null;
        }

        try {
            $moment = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        // February 30 is only a warning for PHP, it would become March 2
        return false === \DateTimeImmutable::getLastErrors() ? $moment : null;
    }

    /** No value at all, which is not the same as one that cannot be read. */
    public static function isEmpty(mixed $value): bool
    {
        return null === $value || (\is_string($value) && '' === trim($value));
    }
}
