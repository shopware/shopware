<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Category\Aggregate\CategoryContentLayout;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutEntity;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutHydrator;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CategoryContentLayoutHydrator::class)]
class CategoryContentLayoutHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new CategoryContentLayoutHydrator($container);
        $container->set(CategoryContentLayoutHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                CategoryContentLayoutDefinition::class,
                SalesChannelDefinition::class,
                ContentLayoutDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(CategoryContentLayoutDefinition::class);
        $id = Uuid::fromStringToHex('assignment-a');
        $categoryId = Uuid::fromStringToHex('category-a');
        $salesChannelId = Uuid::fromStringToHex('sales-channel-a');
        $contentLayoutId = Uuid::fromStringToHex('content-layout-a');

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::fromHexToBytes($id),
            'test.categoryId' => Uuid::fromHexToBytes($categoryId),
            'test.salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
            'test.contentLayoutId' => Uuid::fromHexToBytes($contentLayoutId),
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(CategoryContentLayoutEntity::class, $entity);
        static::assertSame($id, $entity->getId());
        static::assertSame($categoryId, $entity->getCategoryId());
        static::assertSame($salesChannelId, $entity->getSalesChannelId());
        static::assertSame($contentLayoutId, $entity->getContentLayoutId());
        static::assertNull($entity->getSalesChannel());
        static::assertNull($entity->getContentLayout());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
