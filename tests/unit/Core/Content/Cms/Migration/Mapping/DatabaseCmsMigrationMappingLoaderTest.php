<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\App\AppCmsMigrationMappingCollection;
use Shopware\Core\Content\Cms\Migration\App\AppCmsMigrationMappingEntity;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingValidator;
use Shopware\Core\Content\Cms\Migration\Mapping\DatabaseCmsMigrationMappingLoader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(DatabaseCmsMigrationMappingLoader::class)]
class DatabaseCmsMigrationMappingLoaderTest extends TestCase
{
    public function testLoadsStoredAppMappingsByKindAndType(): void
    {
        $loader = $this->createLoader([$this->createStoredMapping('blocks', 'acme-teaser', ['gridLayout' => ['lg' => ['areas' => [['left', 'right']]]]])]);

        static::assertSame(['blocks' => ['acme-teaser' => ['gridLayout' => ['lg' => ['areas' => [['left', 'right']]]]]]], $loader->load());
    }

    public function testLoadsNothingInTheDevEnvironment(): void
    {
        $loader = $this->createLoader([$this->createStoredMapping('blocks', 'acme-teaser', ['layout' => []])], 'dev');

        static::assertSame([], $loader->load());
    }

    public function testRejectsAnInvalidStoredMapping(): void
    {
        $loader = $this->createLoader([$this->createStoredMapping('elements', 'text', ['nodes' => []])]);

        $this->expectExceptionObject(CmsException::migrationInvalidMapping('app_cms_migration_mapping elements/text', '', 'unknown key "nodes", allowed are: layout'));

        $loader->load();
    }

    /**
     * @param list<AppCmsMigrationMappingEntity> $stored
     */
    private function createLoader(array $stored, string $environment = 'prod'): DatabaseCmsMigrationMappingLoader
    {
        return new DatabaseCmsMigrationMappingLoader(
            new CmsMigrationMappingValidator(),
            new StaticEntityRepository([new AppCmsMigrationMappingCollection($stored)]),
            $environment,
        );
    }

    /**
     * @param array<string, mixed> $mapping
     */
    private function createStoredMapping(string $kind, string $type, array $mapping): AppCmsMigrationMappingEntity
    {
        $stored = new AppCmsMigrationMappingEntity();
        $stored->setId($kind . '-' . $type);
        $stored->setKind($kind);
        $stored->setType($type);
        $stored->setMapping($mapping);

        return $stored;
    }
}
