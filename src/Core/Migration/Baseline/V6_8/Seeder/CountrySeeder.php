<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class CountrySeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        foreach ($this->load('country') as $iso => $country) {
            $states = $country['states'] ?? [];
            unset($country['states']);

            $countryId = $this->insertEntities($connection, 'country', 'iso', [$iso => $country])[$iso];

            foreach ($states as $shortCode => $state) {
                $this->insertEntities($connection, 'country_state', 'short_code', [$shortCode => ['country_id' => $countryId, ...$state]]);
            }
        }
    }
}
