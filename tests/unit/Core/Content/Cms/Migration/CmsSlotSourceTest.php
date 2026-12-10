<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlotTranslation\CmsSlotTranslationEntity;
use Shopware\Core\Content\Cms\Migration\CmsSlotSource;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsSlotSource::class)]
class CmsSlotSourceTest extends TestCase
{
    public function testReadsTheConfigOfEveryLanguage(): void
    {
        $german = Uuid::randomHex();
        $slot = $this->slot(['content' => ['value' => 'Own']], [
            Defaults::LANGUAGE_SYSTEM => ['content' => ['value' => 'Hello']],
            $german => ['content' => ['value' => 'Hallo']],
        ]);

        $source = CmsSlotSource::fromSlot($slot, 'sidebar');

        static::assertSame('text', $source->type);
        static::assertSame('sidebar', $source->sectionPosition);
        static::assertSame([
            Defaults::LANGUAGE_SYSTEM => ['content' => ['value' => 'Hello']],
            $german => ['content' => ['value' => 'Hallo']],
        ], $source->configs);
    }

    public function testFallsBackToTheSlotConfigForTheSystemLanguage(): void
    {
        $german = Uuid::randomHex();
        $slot = $this->slot(['content' => ['value' => 'Own']], [$german => ['content' => ['value' => 'Hallo']], Uuid::randomHex() => null]);

        $source = CmsSlotSource::fromSlot($slot, 'main');

        static::assertSame([
            $german => ['content' => ['value' => 'Hallo']],
            Defaults::LANGUAGE_SYSTEM => ['content' => ['value' => 'Own']],
        ], $source->configs);
    }

    public function testUsesAnEmptyConfigForASlotWithoutAny(): void
    {
        $slot = $this->slot(null, []);
        $slot->assign(['translations' => null]);

        static::assertSame([Defaults::LANGUAGE_SYSTEM => []], CmsSlotSource::fromSlot($slot, 'main')->configs);
    }

    /**
     * @param array<string, mixed>|null $config
     * @param array<string, array<string, mixed>|null> $translatedConfigs keyed by language id
     */
    private function slot(?array $config, array $translatedConfigs): CmsSlotEntity
    {
        $translations = new EntityCollection();
        foreach ($translatedConfigs as $languageId => $translatedConfig) {
            $translation = new CmsSlotTranslationEntity();
            $translation->setUniqueIdentifier(Uuid::randomHex());
            $translation->setLanguageId($languageId);
            $translation->assign(['config' => $translatedConfig]);
            $translations->add($translation);
        }

        $slot = new CmsSlotEntity();
        $slot->setId(Uuid::randomHex());
        $slot->setSlot('left');
        $slot->setType('text');
        $slot->assign(['config' => $config]);
        $slot->setTranslations($translations);

        return $slot;
    }
}
