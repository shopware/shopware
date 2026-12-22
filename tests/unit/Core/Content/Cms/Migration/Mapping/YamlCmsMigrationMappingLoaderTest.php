<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationElementMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingSerializer;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingValidator;
use Shopware\Core\Content\Cms\Migration\Mapping\YamlCmsMigrationMappingLoader;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;
use Shopware\Core\Test\Stub\App\StaticSourceResolver;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(YamlCmsMigrationMappingLoader::class)]
class YamlCmsMigrationMappingLoaderTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/_fixtures';

    public function testKeysCoreMappingsByFileName(): void
    {
        $mappings = $this->createLoader()->load();

        static::assertSame('Sw:Content:Text', ($mappings['text'][0] ?? null)?->getName());
        static::assertEqualsCanonicalizing(['text', 'image'], array_keys($mappings));
    }

    public function testABundleMappingReplacesTheCoreMappingOfTheSameType(): void
    {
        $mappings = $this->createLoader(bundles: ['AcmePlugin' => ['path' => self::FIXTURES . '/plugin-bundle']])->load();

        static::assertEquals(
            [new CmsMigrationElementMappingNode('AcmePlugin:Text', ['body' => ['config' => 'content']])],
            $mappings['text'] ?? null,
        );
    }

    public function testReadsAppFilesOnlyInTheDevEnvironment(): void
    {
        $app = new AppEntity();
        $app->setId('app-id');
        $app->setName('AcmeApp');

        $dev = $this->createLoader(apps: [$app], environment: 'dev')->load();
        $prod = $this->createLoader(apps: [$app])->load();

        static::assertEquals([new CmsMigrationElementMappingNode('AcmeApp:Image')], $dev['image'] ?? null);
        static::assertSame('Sw:Media:Image', ($prod['image'][0] ?? null)?->getName());
    }

    public function testReadsTheMappingsOfADirectoryAsTheirFilesHoldThem(): void
    {
        $mappings = $this->createLoader()->readDirectory(self::FIXTURES . '/app/Resources/cms-migration');

        static::assertSame(['image' => ['layout' => [['component' => 'AcmeApp:Image']]]], $mappings);
    }

    public function testRejectsAnInvalidMappingWithItsFileAndPosition(): void
    {
        $this->expectExceptionObject(CmsException::migrationInvalidMapping(
            self::FIXTURES . '/invalid-mapping/text.yaml',
            'layout.0.properties.text',
            'unknown key "plcuk", allowed are: config, map, default, mapTo, mappedFormat',
        ));

        $this->createLoader()->readDirectory(self::FIXTURES . '/invalid-mapping');
    }

    public function testRejectsAFileThatIsNoValidYaml(): void
    {
        try {
            $this->createLoader()->readDirectory(self::FIXTURES . '/invalid-yaml');
            static::fail('An invalid YAML file must be rejected.');
        } catch (CmsException $exception) {
            static::assertStringContainsString('invalid YAML', $exception->getMessage());
            static::assertStringContainsString(self::FIXTURES . '/invalid-yaml/text.yaml', $exception->getMessage());
        }
    }

    /**
     * @param array<string, array{path: string}> $bundles
     * @param list<AppEntity> $apps
     */
    private function createLoader(array $bundles = [], array $apps = [], string $environment = 'prod'): YamlCmsMigrationMappingLoader
    {
        return new YamlCmsMigrationMappingLoader(
            new CmsMigrationMappingValidator(new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class))),
            new CmsMigrationMappingSerializer(),
            new StaticEntityRepository([new AppCollection($apps)]),
            new StaticSourceResolver(['AcmeApp' => new Filesystem(self::FIXTURES . '/app')]),
            $bundles,
            $environment,
            self::FIXTURES . '/core',
        );
    }
}
