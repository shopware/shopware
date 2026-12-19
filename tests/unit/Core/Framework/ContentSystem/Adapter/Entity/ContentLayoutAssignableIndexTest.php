<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Adapter\Entity;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutAssignableIndex::class)]
class ContentLayoutAssignableIndexTest extends TestCase
{
    private int $reads = 0;

    #[TestDox('lists each assignment definition by the entity type it assigns layouts to')]
    public function testListsTheAssignmentDefinitionsByEntityType(): void
    {
        $index = $this->createIndex();

        static::assertSame(['product', 'category', 'landing_page'], array_keys($index->getDefinitions()));
        static::assertInstanceOf(CategoryContentLayoutDefinition::class, $index->getDefinition('category'));
        static::assertNull($index->getDefinition('content_layout'));
    }

    #[TestDox('names the default config key of each entity type that has a default')]
    public function testNamesTheDefaultConfigKeys(): void
    {
        static::assertSame(
            [
                ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT => 'product',
                CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT => 'category',
            ],
            $this->createIndex()->getDefaultConfigKeys(),
        );
    }

    #[TestDox('reads the definitions of the definition registry once, on the first lookup, and not when it is built')]
    public function testReadsTheDefinitionsOnceOnTheFirstLookup(): void
    {
        $definitionRegistry = static::createStub(DefinitionInstanceRegistry::class);
        $definitionRegistry->method('getDefinitions')->willReturnCallback(function (): array {
            ++$this->reads;

            return [new ProductContentLayoutDefinition()];
        });
        $index = new ContentLayoutAssignableIndex($definitionRegistry);

        static::assertSame(0, $this->reads);
        static::assertSame(['product'], array_keys($index->getDefinitions()));
        static::assertInstanceOf(ProductContentLayoutDefinition::class, $index->getDefinition('product'));
        static::assertSame([ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT => 'product'], $index->getDefaultConfigKeys());
        static::assertSame(1, $this->reads);
    }

    private function createIndex(): ContentLayoutAssignableIndex
    {
        $definitionRegistry = static::createStub(DefinitionInstanceRegistry::class);
        $definitionRegistry->method('getDefinitions')->willReturn([
            new ProductContentLayoutDefinition(),
            new CategoryContentLayoutDefinition(),
            new LandingPageContentLayoutDefinition(),
            new ContentLayoutDefinition(),
        ]);

        return new ContentLayoutAssignableIndex($definitionRegistry);
    }
}
