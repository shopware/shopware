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
    public function testLoadsStoredAppMappingsByType(): void
    {
        $loader = $this->createLoader([$this->createStoredMapping('acme-teaser', ['layout' => [['component' => 'AcmeApp:Teaser']]])]);

        static::assertSame(['acme-teaser' => ['layout' => [['component' => 'AcmeApp:Teaser']]]], $loader->load());
    }

    public function testLoadsNothingInTheDevEnvironment(): void
    {
        $loader = $this->createLoader([$this->createStoredMapping('acme-teaser', ['layout' => []])], 'dev');

        static::assertSame([], $loader->load());
    }

    public function testRejectsAnInvalidStoredMapping(): void
    {
        $loader = $this->createLoader([$this->createStoredMapping('text', ['nodes' => []])]);

        $this->expectExceptionObject(CmsException::migrationInvalidMapping('app_cms_migration_mapping text', '', 'unknown key "nodes", allowed are: layout'));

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
    private function createStoredMapping(string $type, array $mapping): AppCmsMigrationMappingEntity
    {
        $stored = new AppCmsMigrationMappingEntity();
        $stored->setId($type);
        $stored->setType($type);
        $stored->setMapping($mapping);

        return $stored;
    }
}
