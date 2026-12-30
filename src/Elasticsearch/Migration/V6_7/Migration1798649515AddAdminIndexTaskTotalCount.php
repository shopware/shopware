<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\AddColumnTrait;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('inventory')]
class Migration1798649515AddAdminIndexTaskTotalCount extends MigrationStep
{
    use AddColumnTrait;

    public function getCreationTimestamp(): int
    {
        return 1798649515;
    }

    public function update(Connection $connection): void
    {
        $this->addColumn($connection, 'admin_elasticsearch_index_task', 'total_count', 'INT');
    }
}
