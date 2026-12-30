<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class TaxSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        $taxIds = $this->insertEntities($connection, 'tax', 'name', $this->load('tax'));
        $typeIds = $this->insertEntities($connection, 'tax_rule_type', 'technical_name', $this->load('tax_rule_type'));
        $countryIds = $this->fetchIds($connection, 'country', 'iso');

        foreach ($this->load('tax_rule') as $rule) {
            $this->insert($connection, 'tax_rule', [
                'id' => $this->id(),
                'tax_id' => $taxIds[$rule['tax']],
                'tax_rule_type_id' => $typeIds[$rule['type']],
                'country_id' => $countryIds[$rule['country']],
                ...array_diff_key($rule, ['tax' => true, 'type' => true, 'country' => true]),
            ]);
        }
    }
}
