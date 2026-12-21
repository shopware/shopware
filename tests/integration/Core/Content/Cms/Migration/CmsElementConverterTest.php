<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cms\Migration;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\CmsElementConverter;
use Shopware\Core\Content\Cms\Migration\CmsSlotSource;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingLoader;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingSerializer;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\ContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\StoredSchemaResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * @internal
 */
#[Package('discovery')]
class CmsElementConverterTest extends TestCase
{
    use KernelTestBehaviour;

    public function testKeepsAPercentSignOfAMappedFormat(): void
    {
        $converter = $this->createConverter(['acme-heading' => ['layout' => [[
            'component' => 'Sw:Content:Text',
            'properties' => ['text' => ['config' => 'content', 'mappedFormat' => '<h1 style="width:100%">%s</h1>']],
        ]]]]);
        $source = new CmsSlotSource('acme-heading', [Defaults::LANGUAGE_SYSTEM => ['content' => ['source' => 'mapped', 'value' => 'product.name']]]);

        $nodes = $converter->convertSlot($source, 'product');

        static::assertSame([Defaults::LANGUAGE_SYSTEM => '<h1 style="width:100%">{{map:product.name}}</h1>'], $nodes[0]->properties['text']);
    }

    public function testRejectsAPropertyTheElementTypeDoesNotHaveWithItsPosition(): void
    {
        $converter = $this->createConverter(['acme-gallery' => ['layout' => [[
            'component' => 'Sw:Grid:Container',
            'slots' => ['content' => [['component' => 'Sw:Media:Gallery', 'properties' => ['showMagnifer' => ['config' => 'zoom']]]]],
        ]]]]);

        try {
            $converter->convertSlot(new CmsSlotSource('acme-gallery', [Defaults::LANGUAGE_SYSTEM => []]), 'product');
            static::fail('A misspelled property must be rejected.');
        } catch (CmsException $exception) {
            static::assertSame(CmsException::MIGRATION_INVALID_MAPPING, $exception->getErrorCode());
            static::assertStringContainsString('"acme-gallery"', $exception->getMessage());
            static::assertStringContainsString('layout.0.slots.content.0.properties.showMagnifer', $exception->getMessage());
            static::assertStringContainsString('showMagnifier', $exception->getMessage());
        }
    }

    public function testFailsForAMappingNamingAnElementTypeOrPresetThatIsNotRegistered(): void
    {
        $converter = $this->createConverter([
            'acme-widget' => ['layout' => [['component' => 'Acme:Widget']]],
            'acme-bundle' => ['layout' => [['preset' => 'Acme:Bundle']]],
        ]);

        foreach (['acme-widget', 'acme-bundle'] as $type) {
            try {
                $converter->convertSlot(new CmsSlotSource($type, [Defaults::LANGUAGE_SYSTEM => []]), 'product');
                static::fail('A mapping naming something unregistered must fail the migration.');
            } catch (CmsException $exception) {
                static::assertEquals(CmsException::migrationElementNotMapped($type), $exception);
            }
        }
    }

    public function testAcceptsTheKeyATypeStoresAReferencedValueUnder(): void
    {
        $converter = $this->createConverter(['acme-image' => ['layout' => [[
            'component' => 'Sw:Media:Image',
            'properties' => ['mediaId' => ['config' => 'media', 'mapTo' => 'media']],
        ]]]]);

        $nodes = $converter->convertSlot(new CmsSlotSource('acme-image', [Defaults::LANGUAGE_SYSTEM => ['media' => ['source' => 'static', 'value' => 'media-id']]]), 'product');

        static::assertSame('media-id', $nodes[0]->properties['mediaId']);
    }

    /**
     * @param array<string, array<string, mixed>> $mappings keyed by the old element type
     */
    private function createConverter(array $mappings): CmsElementConverter
    {
        $serializer = new CmsMigrationMappingSerializer();
        $mappings = array_map(static fn (array $mapping): array => $serializer->denormalize($mapping), $mappings);
        $loader = new class($mappings) extends AbstractCmsMigrationMappingLoader {
            /**
             * @param array<array-key, list<AbstractCmsMigrationMappingNode>> $mappings
             */
            public function __construct(private readonly array $mappings)
            {
            }

            public function load(): array
            {
                return $this->mappings;
            }
        };
        $container = static::getContainer();

        return new CmsElementConverter(
            new CmsMigrationMappingRegistry([$loader]),
            $container->get(ContentSystemLayoutPresetRegistry::class),
            $container->get(ContentSystemElementTypeRegistry::class),
            $container->get(StoredMappingInspector::class),
            $container->get(StoredSchemaResolver::class),
        );
    }
}
