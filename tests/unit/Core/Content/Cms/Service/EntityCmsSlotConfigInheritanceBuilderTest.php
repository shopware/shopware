<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Service\EntityCmsSlotConfigInheritanceBuilder;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationCollection;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationEntity;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageLoaderInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;

/**
 * @internal
 */
#[Package('discovery')]
#[Group('store-api')]
#[CoversClass(EntityCmsSlotConfigInheritanceBuilder::class)]
class EntityCmsSlotConfigInheritanceBuilderTest extends TestCase
{
    public function testBuildMergesSlotConfigAlongExplicitParentLanguageChain(): void
    {
        $childLanguageId = Uuid::randomHex();
        $parentLanguageId = Uuid::randomHex();
        $grandParentLanguageId = Uuid::randomHex();

        $builder = new EntityCmsSlotConfigInheritanceBuilder(
            $this->createLanguageLoader([
                $childLanguageId => $parentLanguageId,
                $parentLanguageId => $grandParentLanguageId,
                $grandParentLanguageId => null,
            ]),
        );

        $translations = new ProductTranslationCollection([
            $this->createTranslation($grandParentLanguageId, [
                'slot-a' => ['headline' => ['value' => 'grand-parent']],
            ]),
            $this->createTranslation($parentLanguageId, [
                'slot-a' => ['headline' => ['value' => 'parent']],
                'slot-b' => ['headline' => ['value' => 'parent']],
            ]),
            $this->createTranslation($childLanguageId, [
                'slot-b' => ['headline' => ['value' => 'child']],
            ]),
        ]);

        $result = $builder->build($translations, $this->createSalesChannelContext($childLanguageId));

        static::assertSame([
            'slot-a' => ['headline' => ['value' => 'parent']],
            'slot-b' => ['headline' => ['value' => 'child']],
        ], $result);
    }

    public function testBuildRetainsParentLanguageFieldsWhenChildOverridesPartialSlot(): void
    {
        $childLanguageId = Uuid::randomHex();
        $parentLanguageId = Uuid::randomHex();

        $builder = new EntityCmsSlotConfigInheritanceBuilder(
            $this->createLanguageLoader([
                $childLanguageId => $parentLanguageId,
                $parentLanguageId => null,
            ]),
        );

        $translations = new ProductTranslationCollection([
            $this->createTranslation($parentLanguageId, [
                'slot-a' => [
                    'headline' => ['value' => 'parent headline'],
                    'content' => ['value' => 'parent content'],
                ],
            ]),
            $this->createTranslation($childLanguageId, [
                'slot-a' => [
                    'content' => ['value' => 'child content'],
                ],
            ]),
        ]);

        $result = $builder->build($translations, $this->createSalesChannelContext($childLanguageId));

        static::assertSame([
            'slot-a' => [
                'headline' => ['value' => 'parent headline'],
                'content' => ['value' => 'child content'],
            ],
        ], $result);
    }

    public function testBuildDoesNotMergeSystemLanguageWithoutExplicitParent(): void
    {
        $childLanguageId = Uuid::randomHex();
        $systemLanguageId = Uuid::randomHex();

        $builder = new EntityCmsSlotConfigInheritanceBuilder(
            $this->createLanguageLoader([
                $childLanguageId => null,
                $systemLanguageId => null,
            ]),
        );

        $translations = new ProductTranslationCollection([
            $this->createTranslation($systemLanguageId, [
                'slot-a' => ['headline' => ['value' => 'system']],
            ]),
        ]);

        $result = $builder->build($translations, $this->createSalesChannelContext($childLanguageId));

        static::assertNull($result);
    }

    public function testBuildReturnsNullWithoutLoadingLanguagesWhenNoSlotConfigsExist(): void
    {
        $languageId = Uuid::randomHex();
        $builder = new EntityCmsSlotConfigInheritanceBuilder($this->createThrowingLanguageLoader());

        static::assertNull($builder->build(null, $this->createSalesChannelContext($languageId)));

        $emptyTranslation = new ProductTranslationEntity();
        $emptyTranslation->setUniqueIdentifier('translation-' . $languageId);
        $emptyTranslation->setLanguageId($languageId);

        static::assertNull($builder->build(
            new ProductTranslationCollection([$emptyTranslation]),
            $this->createSalesChannelContext($languageId),
        ));
    }

    public function testBuildSkipsLoadingLanguagesWhenOnlyCurrentLanguageHasSlotConfig(): void
    {
        $languageId = Uuid::randomHex();
        $builder = new EntityCmsSlotConfigInheritanceBuilder($this->createThrowingLanguageLoader());

        $translations = new ProductTranslationCollection([
            $this->createTranslation($languageId, [
                'slot-a' => ['headline' => ['value' => 'current']],
            ]),
        ]);

        static::assertSame(
            ['slot-a' => ['headline' => ['value' => 'current']]],
            $builder->build($translations, $this->createSalesChannelContext($languageId)),
        );

        $emptyFieldTranslations = new ProductTranslationCollection([
            $this->createTranslation($languageId, [
                'slot-a' => [],
            ]),
        ]);

        static::assertNull($builder->build($emptyFieldTranslations, $this->createSalesChannelContext($languageId)));
    }

    private function createThrowingLanguageLoader(): LanguageLoaderInterface
    {
        $languageLoader = static::createStub(LanguageLoaderInterface::class);
        $languageLoader->method('loadLanguages')
            ->willThrowException(new \RuntimeException('Languages should not be loaded.'));

        return $languageLoader;
    }

    /**
     * @param array<string, array<string, mixed>> $slotConfig
     */
    private function createTranslation(string $languageId, array $slotConfig): ProductTranslationEntity
    {
        $translation = new ProductTranslationEntity();
        $translation->setUniqueIdentifier('translation-' . $languageId);
        $translation->setLanguageId($languageId);
        $translation->setSlotConfig($slotConfig);

        return $translation;
    }

    /**
     * @param array<string, ?string> $parentLanguageIds
     */
    private function createLanguageLoader(array $parentLanguageIds): LanguageLoaderInterface
    {
        $languages = [];
        foreach ($parentLanguageIds as $languageId => $parentLanguageId) {
            $languages[$languageId] = ['id' => $languageId, 'code' => 'en-GB', 'parentId' => $parentLanguageId];
        }

        $languageLoader = static::createStub(LanguageLoaderInterface::class);
        $languageLoader->method('loadLanguages')->willReturn($languages);

        return $languageLoader;
    }

    private function createSalesChannelContext(string $languageId): SalesChannelContext
    {
        return Generator::generateSalesChannelContext(new Context(
            new SalesChannelApiSource(Uuid::randomHex()),
            [],
            languageIdChain: [$languageId],
        ));
    }
}
