<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Adapter\Entity;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\AbstractContentLayoutAssignableDefinition;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AbstractContentLayoutAssignableDefinition::class)]
class AbstractContentLayoutAssignableDefinitionTest extends TestCase
{
    /**
     * @return iterable<string, array{AbstractContentLayoutAssignableDefinition, string}>
     */
    public static function definitionProvider(): iterable
    {
        yield 'product' => [new ProductContentLayoutDefinition(), 'product_id'];
        yield 'category' => [new CategoryContentLayoutDefinition(), 'category_id'];
        yield 'landing page' => [new LandingPageContentLayoutDefinition(), 'landing_page_id'];
    }

    #[DataProvider('definitionProvider')]
    public function testNamesTheColumnOfTheAssignedEntity(AbstractContentLayoutAssignableDefinition $definition, string $column): void
    {
        static::assertSame($column, $definition->getContentLayoutEntityIdColumn());
    }
}
