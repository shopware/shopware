<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;

/**
 * One old slot as the migration reads it: its element type, its config in every language and where its block sits.
 *
 * @internal
 */
#[Package('discovery')]
final readonly class CmsSlotSource
{
    /**
     * @param array<string, array<string, mixed>> $configs the slot config keyed by language id, always holding the system language
     * @param string $sectionPosition `main` or `sidebar`, the position of the slot's block in its section
     */
    public function __construct(
        public string $name,
        public string $type,
        public array $configs,
        public string $sectionPosition = 'main',
    ) {
    }

    /**
     * The system language falls back to the slot's own config, because the old CMS can write a slot without a
     * translation row for it.
     */
    public static function fromSlot(CmsSlotEntity $slot, string $sectionPosition): self
    {
        $configs = [];
        foreach ($slot->getTranslations() ?? [] as $translation) {
            if (\is_array($translation->getConfig())) {
                $configs[$translation->getLanguageId()] = $translation->getConfig();
            }
        }

        $configs[Defaults::LANGUAGE_SYSTEM] ??= $slot->getConfig() ?? [];

        return new self($slot->getSlot(), $slot->getType(), $configs, $sectionPosition);
    }
}
