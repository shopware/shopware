<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Category;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Category\CategoryHydrator;
use Shopware\Core\Content\Cms\CmsPageDefinition;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\ProductStream\Aggregate\ProductStreamTranslation\ProductStreamTranslationDefinition;
use Shopware\Core\Content\ProductStream\ProductStreamDefinition;
use Shopware\Core\Content\ProductStream\ProductStreamHydrator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CategoryHydrator::class)]
class CategoryHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new CategoryHydrator($container);
        $container->set(CategoryHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                CategoryDefinition::class,
                CategoryTranslationDefinition::class,
                MediaDefinition::class,
                CmsPageDefinition::class,
                ProductStreamDefinition::class,
                ProductStreamTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(CategoryDefinition::class);
        $id = Uuid::randomBytes();
        $parentId = Uuid::randomBytes();
        $afterId = Uuid::randomBytes();
        $streamId = Uuid::randomBytes();
        $productId = Uuid::randomHex();
        $container->set(ProductStreamHydrator::class, new ProductStreamHydrator($container));

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'test.parentId' => $parentId,
            'test.afterCategoryId' => $afterId,
            'test.level' => '2',
            'test.path' => '|' . Uuid::fromBytesToHex($parentId) . '|',
            'test.childCount' => '3',
            'test.autoIncrement' => '42',
            'test.type' => 'page',
            'test.productAssignmentType' => 'product_stream',
            'test.visible' => '1',
            'test.active' => '1',
            'test.displayNestedProducts' => '0',
            'test.name' => 'Clothing',
            'test.translation.name' => 'Clothing',
            'test.customFields' => '{"foo":7}',
            'test.translation.customFields' => '{"foo":7}',
            'test.productStreamId' => $streamId,
            'test.productStream.id' => $streamId,
            'test.productStream.name' => 'Clothing products',
            'test.productStream.translation.name' => 'Clothing products',
            'test.products.id_mapping' => strtoupper($productId),
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(CategoryEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Defaults::LIVE_VERSION, $entity->getVersionId());
        static::assertSame(Uuid::fromBytesToHex($parentId), $entity->getParentId());
        static::assertSame(Uuid::fromBytesToHex($afterId), $entity->getAfterCategoryId());
        static::assertSame(2, $entity->getLevel());
        static::assertSame('|' . Uuid::fromBytesToHex($parentId) . '|', $entity->getPath());
        static::assertSame(3, $entity->getChildCount());
        static::assertSame(42, $entity->getAutoIncrement());
        static::assertTrue($entity->getVisible());
        static::assertTrue($entity->getActive());
        static::assertFalse($entity->getDisplayNestedProducts());
        static::assertSame('page', $entity->getType());
        static::assertSame('product_stream', $entity->getProductAssignmentType());
        static::assertSame('Clothing', $entity->getName());
        static::assertSame(['foo' => 7], $entity->getCustomFields());
        $stream = $entity->getProductStream();
        static::assertNotNull($stream);
        static::assertSame(Uuid::fromBytesToHex($streamId), $stream->getId());
        static::assertSame('Clothing products', $stream->getName());
        $mapping = $entity->getExtension(EntityReader::INTERNAL_MAPPING_STORAGE);
        static::assertInstanceOf(ArrayStruct::class, $mapping);
        static::assertSame([$productId], $mapping->get('products'));
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
