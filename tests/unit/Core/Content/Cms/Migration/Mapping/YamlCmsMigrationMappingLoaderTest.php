<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingValidator;
use Shopware\Core\Content\Cms\Migration\Mapping\YamlCmsMigrationMappingLoader;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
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

    public function testKeysCoreMappingsByKindAndFileName(): void
    {
        $mappings = $this->createLoader()->load();

        static::assertSame('Sw:Content:Text', $mappings['elements']['text']['layout'][0]['component'] ?? null);
        static::assertArrayHasKey('image', $mappings['elements']);
        static::assertSame(['image-text'], array_keys($mappings['blocks']));
    }

    public function testABundleMappingReplacesTheCoreMappingOfTheSameType(): void
    {
        $mappings = $this->createLoader(bundles: ['AcmePlugin' => ['path' => self::FIXTURES . '/plugin-bundle']])->load();

        static::assertSame(
            [['component' => 'AcmePlugin:Text', 'properties' => ['body' => ['config' => 'content']]]],
            $mappings['elements']['text']['layout'] ?? null,
        );
    }

    public function testReadsAppFilesOnlyInTheDevEnvironment(): void
    {
        $app = new AppEntity();
        $app->setId('app-id');
        $app->setName('AcmeApp');

        $dev = $this->createLoader(apps: [$app], environment: 'dev')->load();
        $prod = $this->createLoader(apps: [$app])->load();

        static::assertSame([['component' => 'AcmeApp:Image']], $dev['elements']['image']['layout'] ?? null);
        static::assertSame('Sw:Media:Image', $prod['elements']['image']['layout'][0]['component'] ?? null);
    }

    public function testRejectsAnInvalidMappingWithItsFileAndPosition(): void
    {
        $this->expectExceptionObject(CmsException::migrationInvalidMapping(
            self::FIXTURES . '/invalid-mapping/elements/text.yaml',
            'layout.0.properties.text',
            'unknown key "plcuk", allowed are: config, slot, map, default, mapTo, mappedFormat',
        ));

        $this->createLoader()->loadDirectory(self::FIXTURES . '/invalid-mapping');
    }

    /**
     * @param array<string, array{path: string}> $bundles
     * @param list<AppEntity> $apps
     */
    private function createLoader(array $bundles = [], array $apps = [], string $environment = 'prod'): YamlCmsMigrationMappingLoader
    {
        return new YamlCmsMigrationMappingLoader(
            new CmsMigrationMappingValidator(),
            new StaticEntityRepository([new AppCollection($apps)]),
            new StaticSourceResolver(['AcmeApp' => new Filesystem(self::FIXTURES . '/app')]),
            $bundles,
            $environment,
            self::FIXTURES . '/core',
        );
    }
}
