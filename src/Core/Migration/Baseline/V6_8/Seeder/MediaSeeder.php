<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class MediaSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        $thumbnailSizeIds = [];
        foreach ($this->load('media_thumbnail_size') as [$width, $height]) {
            $thumbnailSizeIds[$width . 'x' . $height] = $this->id();
            $this->insert($connection, 'media_thumbnail_size', ['id' => $thumbnailSizeIds[$width . 'x' . $height], 'width' => $width, 'height' => $height]);
        }

        foreach ($this->load('media_folder') as $entity => $folder) {
            $defaultFolderId = $this->id();
            $this->insert($connection, 'media_default_folder', ['id' => $defaultFolderId, 'entity' => $entity]);

            $configurationId = $this->id();
            $this->insert($connection, 'media_folder_configuration', ['id' => $configurationId, ...$folder['configuration']]);

            foreach ($folder['thumbnail_sizes'] as [$width, $height]) {
                $this->insert($connection, 'media_folder_configuration_media_thumbnail_size', [
                    'media_folder_configuration_id' => $configurationId,
                    'media_thumbnail_size_id' => $thumbnailSizeIds[$width . 'x' . $height],
                ], false);
            }

            unset($folder['configuration'], $folder['thumbnail_sizes']);
            $this->insert($connection, 'media_folder', [
                'id' => $this->id(),
                'default_folder_id' => $defaultFolderId,
                'media_folder_configuration_id' => $configurationId,
                ...$folder,
            ]);
        }
    }
}
