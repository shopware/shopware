<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductReview;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewEntity;
use Shopware\Core\Content\Product\Aggregate\ProductReview\ProductReviewHydrator;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(ProductReviewHydrator::class)]
class ProductReviewHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductReviewHydrator($container);
        $container->set(ProductReviewHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductReviewDefinition::class,
                ProductDefinition::class,
                CustomerDefinition::class,
                SalesChannelDefinition::class,
                LanguageDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductReviewDefinition::class);
        $id = Uuid::randomBytes();
        $productId = Uuid::randomBytes();
        $customerId = Uuid::randomBytes();
        $salesChannelId = Uuid::randomBytes();
        $languageId = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.productId' => $productId,
            'test.customerId' => $customerId,
            'test.salesChannelId' => $salesChannelId,
            'test.languageId' => $languageId,
            'test.externalUser' => 'Jane',
            'test.externalEmail' => 'jane@example.com',
            'test.title' => 'Great shirt',
            'test.content' => 'Comfortable material.',
            'test.comment' => 'Thank you!',
            'test.points' => '4.5',
            'test.status' => '1',
            'test.customFields' => '{"foo":7}',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductReviewEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Uuid::fromBytesToHex($productId), $entity->getProductId());
        static::assertSame(Uuid::fromBytesToHex($customerId), $entity->getCustomerId());
        static::assertSame(Uuid::fromBytesToHex($salesChannelId), $entity->getSalesChannelId());
        static::assertSame(Uuid::fromBytesToHex($languageId), $entity->getLanguageId());
        static::assertSame('Jane', $entity->getExternalUser());
        static::assertSame('jane@example.com', $entity->getExternalEmail());
        static::assertSame('Great shirt', $entity->getTitle());
        static::assertSame('Comfortable material.', $entity->getContent());
        static::assertSame('Thank you!', $entity->getComment());
        static::assertSame(4.5, $entity->getPoints());
        static::assertTrue($entity->getStatus());
        static::assertSame(['foo' => 7], $entity->getCustomFields());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
