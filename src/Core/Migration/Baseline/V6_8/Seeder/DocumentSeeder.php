<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class DocumentSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        $typeIds = $this->insertEntities($connection, 'document_type', 'technical_name', $this->load('document_type'));

        foreach ($this->load('document_base_config') as $name => $config) {
            $typeId = $typeIds[$config['document_type']];
            $assignmentTypeName = $config['assignment_type_name'];
            $config['config'] = $this->resolveReferences($connection, $config['config']);
            unset($config['document_type'], $config['assignment_type_name']);

            $configId = $this->id();
            $this->insert($connection, 'document_base_config', ['id' => $configId, 'name' => $name, 'document_type_id' => $typeId, ...$config]);

            // without a sales channel the configuration is used for all of them
            $this->insert($connection, 'document_base_config_sales_channel', [
                'id' => $this->id(),
                'document_base_config_id' => $configId,
                'document_type_id' => $typeId,
                'type_name' => $assignmentTypeName,
            ]);
        }
    }
}
