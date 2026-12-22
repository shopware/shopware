<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax\Source;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
final readonly class PublishedCountryRates
{
    /**
     * @param list<int|float> $reduced ascending, without duplicates
     * @param array<string, int|float>|null $upcomingStandard 'Y-m-d' => standard rate that differs from the one before, null when the source does not report upcoming rates
     * @param list<int|float> $parking every national parking rate, ascending, without duplicates
     */
    public function __construct(
        public string $iso,
        public int|float $standard,
        public array $reduced,
        public array $parking = [],
        public ?array $upcomingStandard = [],
    ) {
    }
}
