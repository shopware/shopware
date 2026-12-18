<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Category\Aggregate\CategoryContentLayout;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\Product\ContentSystem\DataLoader\ProductListingDataLoader;
use Shopware\Core\Content\Product\ContentSystem\DataLoader\ProductListingLoaderConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CategoryContentLayoutDefinition::class)]
class CategoryContentLayoutDefinitionTest extends TestCase
{
    public function testProvidesProductListingWithProductCardAssociationsAsPageDataRequirement(): void
    {
        $requirements = (new CategoryContentLayoutDefinition())->getPageDataRequirements();
        $productListing = array_values(array_filter($requirements, static fn (DataRequirement $requirement): bool => $requirement->key === 'productListing'));

        static::assertCount(1, $productListing);
        static::assertSame(ProductListingDataLoader::SOURCE, $productListing[0]->source);
        static::assertEquals(
            new ProductListingLoaderConfig(
                property: 'categoryId',
                associations: ['cover', 'cover.media', 'cover.media.thumbnails', 'manufacturer', 'media.media', 'properties.group'],
            ),
            $productListing[0]->config,
        );
    }
}
