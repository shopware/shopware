<?php declare(strict_types=1);

namespace Shopware\Storefront\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\AbstractBaselineSeeder;

/**
 * @internal
 */
#[Package('framework')]
class ThemeSeeder extends AbstractBaselineSeeder
{
    public function seed(Connection $connection): void
    {
        $defaultFolderId = $this->id();
        $this->insert($connection, 'media_default_folder', ['id' => $defaultFolderId, 'entity' => 'theme']);

        $configurationId = $this->id();
        $this->insert($connection, 'media_folder_configuration', [
            'id' => $configurationId,
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
            'no_association' => 1,
        ]);

        $this->insert($connection, 'media_folder', [
            'id' => $this->id(),
            'default_folder_id' => $defaultFolderId,
            'media_folder_configuration_id' => $configurationId,
            'name' => 'Theme Media',
            'child_count' => 0,
            'use_parent_configuration' => 1,
        ]);
    }
}
