<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax\Source;

use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
final class PublishedRate
{
    private const MAX_PLAUSIBLE_RATE = 30;

    /**
     * @return int|float the rate with three decimals at most, an int when it has no fraction
     */
    public static function parse(string $value, string $source): int|float
    {
        $value = trim($value);
        if (!is_numeric($value)) {
            throw TaxException::publishedRatesUnusable($source, \sprintf('unreadable rate value "%s"', $value));
        }

        return self::normalize((float) $value);
    }

    public static function normalize(int|float $rate): int|float
    {
        $rounded = round((float) $rate, 3);

        return floor($rounded) === $rounded ? (int) $rounded : $rounded;
    }

    public static function assertPlausible(int|float $rate, string $source, string $context): int|float
    {
        if ($rate <= 0 || $rate > self::MAX_PLAUSIBLE_RATE) {
            throw TaxException::publishedRatesUnusable($source, \sprintf('the rate %s %s is outside the plausible range', $rate, $context));
        }

        return $rate;
    }

    /**
     * @param list<int|float> $rates
     *
     * @return list<int|float>
     */
    public static function sort(array $rates): array
    {
        $rates = array_values(array_unique($rates));
        sort($rates);

        return $rates;
    }
}
