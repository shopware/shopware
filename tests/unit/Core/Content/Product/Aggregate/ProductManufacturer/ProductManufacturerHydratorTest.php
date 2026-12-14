<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductManufacturer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileDefinition;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderDefinition;
use Shopware\Core\Content\Media\Aggregate\MediaTranslation\MediaTranslationDefinition;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaHydrator;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerEntity;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerHydrator;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturerTranslation\ProductManufacturerTranslationDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\UserDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductManufacturerHydrator::class)]
class ProductManufacturerHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductManufacturerHydrator($container);
        $container->set(ProductManufacturerHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductManufacturerDefinition::class,
                ProductManufacturerTranslationDefinition::class,
                MediaDefinition::class,
                MediaTranslationDefinition::class,
                MediaFolderDefinition::class,
                DocumentFileDefinition::class,
                UserDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductManufacturerDefinition::class);
        $id = Uuid::randomBytes();
        $mediaId = Uuid::randomBytes();
        $container->set(MediaHydrator::class, new MediaHydrator($container));

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'test.mediaId' => $mediaId,
            'test.name' => 'Acme',
            'test.translation.name' => 'Acme',
            'test.link' => 'https://example.com',
            'test.translation.link' => 'https://example.com',
            'test.customFields' => '{"foo":7,"unset":null}',
            'test.translation.customFields' => '{"foo":7,"unset":null}',
            'test.media.id' => $mediaId,
            'test.media.fileName' => 'acme-logo',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductManufacturerEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Defaults::LIVE_VERSION, $entity->getVersionId());
        static::assertSame('Acme', $entity->getName());
        static::assertSame('Acme', $entity->getTranslation('name'));
        static::assertSame('https://example.com', $entity->getLink());
        static::assertSame(['foo' => 7, 'unset' => null], $entity->getCustomFields());
        static::assertSame(['foo' => 7], $entity->getTranslation('customFields'));
        $media = $entity->getMedia();
        static::assertNotNull($media);
        static::assertSame(Uuid::fromBytesToHex($mediaId), $media->getId());
        static::assertSame('acme-logo', $media->getFileName());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
