<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('checkout')]
class Migration1797413513AddDocumentViewerToOrderEditorRoles extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797413513;
    }

    public function update(Connection $connection): void
    {
        $this->addAdditionalPrivileges($connection, [
            'order.editor' => [
                'document.viewer',
                'document_base_config:read',
                'document_base_config_sales_channel:read',
            ],
        ]);
    }
}
