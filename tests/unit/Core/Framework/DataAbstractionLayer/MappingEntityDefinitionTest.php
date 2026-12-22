<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\MappingEntityClassesException;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MappingEntityDefinition::class)]
class MappingEntityDefinitionTest extends TestCase
{
    public function testGetCollectionClassThrowsForTheMappingEntity(): void
    {
        $this->expectMappingEntityClassesException();

        (new ProductCategoryDefinition())->getCollectionClass();
    }

    public function testGetEntityClassThrowsForTheMappingEntity(): void
    {
        $this->expectMappingEntityClassesException();

        (new ProductCategoryDefinition())->getEntityClass();
    }

    private function expectMappingEntityClassesException(): void
    {
        $this->expectExceptionObject(MappingEntityClassesException::forEntity('product_category'));
    }
}
