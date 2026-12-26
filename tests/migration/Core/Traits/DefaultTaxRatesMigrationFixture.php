<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\Traits;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Migration\Traits\AbstractDefaultTaxRatesMigration;

/**
 * @internal
 *
 * @phpstan-import-type Rates from AbstractDefaultTaxRatesMigration
 * @phpstan-import-type UpcomingRates from AbstractDefaultTaxRatesMigration
 */
#[Package('checkout')]
class DefaultTaxRatesMigrationFixture extends AbstractDefaultTaxRatesMigration
{
    /**
     * @param Rates $rates
     * @param UpcomingRates $upcoming
     * @param Rates $insertedRates
     * @param UpcomingRates $insertedUpcoming
     */
    public function __construct(
        private readonly array $rates = [],
        private readonly array $upcoming = [],
        private readonly array $insertedRates = [],
        private readonly array $insertedUpcoming = [],
        private readonly int $creationTimestamp = 1800000000,
    ) {
    }

    public function getCreationTimestamp(): int
    {
        return $this->creationTimestamp;
    }

    protected function rates(): array
    {
        return $this->rates;
    }

    protected function upcoming(): array
    {
        return $this->upcoming;
    }

    protected function insertedRates(): array
    {
        return $this->insertedRates;
    }

    protected function insertedUpcoming(): array
    {
        return $this->insertedUpcoming;
    }
}
