<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class CmsSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        $version = $this->liveVersion();

        foreach ($this->load('cms_page') as $page) {
            $sections = $page['sections'];
            $translations = $page['translations'];
            // a layout that is referenced by the code has the same id in every installation
            $pageId = isset($page['id']) ? Uuid::fromHexToBytes($page['id']) : $this->id();
            unset($page['sections'], $page['translations'], $page['id']);

            $this->insert($connection, 'cms_page', ['id' => $pageId, 'version_id' => $version, ...$page]);
            $this->translate($connection, 'cms_page_translation', ['cms_page_id' => $pageId, 'cms_page_version_id' => $version], $translations);

            foreach ($sections as $section) {
                $blocks = $section['blocks'];
                unset($section['blocks']);

                $sectionId = $this->id();
                $this->insert($connection, 'cms_section', ['id' => $sectionId, 'version_id' => $version, 'cms_page_id' => $pageId, 'cms_page_version_id' => $version, ...$section]);

                foreach ($blocks as $block) {
                    $slots = $block['slots'];
                    unset($block['slots']);

                    $blockId = $this->id();
                    $this->insert($connection, 'cms_block', ['id' => $blockId, 'version_id' => $version, 'cms_section_id' => $sectionId, 'cms_section_version_id' => $version, ...$block]);

                    foreach ($slots as $slot) {
                        $slotTranslations = $slot['translations'];
                        unset($slot['translations']);

                        $slotId = $this->id();
                        $this->insert($connection, 'cms_slot', ['id' => $slotId, 'version_id' => $version, 'cms_block_id' => $blockId, 'cms_block_version_id' => $version, ...$slot]);
                        $this->translate($connection, 'cms_slot_translation', ['cms_slot_id' => $slotId, 'cms_slot_version_id' => $version], $slotTranslations);
                    }
                }
            }
        }
    }
}
