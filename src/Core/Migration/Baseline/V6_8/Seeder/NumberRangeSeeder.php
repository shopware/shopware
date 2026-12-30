<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class NumberRangeSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        foreach ($this->load('number_range') as $technicalName => $type) {
            $numberRange = $type['number_range'];
            unset($type['number_range']);

            $typeId = $this->insertEntities($connection, 'number_range_type', 'technical_name', [$technicalName => $type])[$technicalName];

            $numberRangeId = $this->id();
            $translations = $numberRange['translations'];
            unset($numberRange['translations']);

            $this->insert($connection, 'number_range', ['id' => $numberRangeId, 'type_id' => $typeId, ...$numberRange]);
            $this->translate($connection, 'number_range_translation', ['number_range_id' => $numberRangeId], $translations);
        }
    }
}
