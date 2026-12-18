<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\App;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\App\AppCmsMigrationMappingCollection;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingPersister;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingSerializer;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingValidator;
use Shopware\Core\Content\Cms\Migration\Mapping\YamlCmsMigrationMappingLoader;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\Lifecycle\Context\AppPersistContext;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;
use Shopware\Core\Test\Stub\App\StaticSourceResolver;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationMappingPersister::class)]
class CmsMigrationMappingPersisterTest extends TestCase
{
    private const APP_FILES = __DIR__ . '/../Mapping/_fixtures/app';

    public function testReplacesTheStoredMappingsOfTheAppWithTheShippedOnes(): void
    {
        $repository = StaticEntityRepository::of(AppCmsMigrationMappingCollection::class, [['stale-mapping-id']]);

        $this->createPersister($repository)->persist($this->createContext(self::APP_FILES));

        static::assertSame([[['id' => 'stale-mapping-id']]], $repository->deletes);
        static::assertCount(1, $repository->creates);
        $created = $repository->creates[0][0];
        static::assertSame(['app-id', 'image', ['layout' => [['component' => 'AcmeApp:Image']]]], [$created['appId'], $created['type'], $created['mapping']]);
    }

    public function testRemovesTheStoredMappingsOfAnAppThatShipsNoneAnymoreAndReloadsTheMappings(): void
    {
        $repository = StaticEntityRepository::of(AppCmsMigrationMappingCollection::class, [['stale-mapping-id']]);
        $registry = $this->createMock(CmsMigrationMappingRegistry::class);
        $registry->expects($this->once())->method('reset');

        $this->createPersister($repository, $registry)->persist($this->createContext(__DIR__ . '/does-not-exist'));

        static::assertSame([[['id' => 'stale-mapping-id']]], $repository->deletes);
        static::assertSame([], $repository->creates);
    }

    public function testWritesNothingForAnAppWithoutMappings(): void
    {
        $repository = StaticEntityRepository::of(AppCmsMigrationMappingCollection::class, [[]]);

        $this->createPersister($repository)->persist($this->createContext(__DIR__ . '/does-not-exist'));

        static::assertSame([], $repository->creates);
        static::assertSame([], $repository->deletes);
    }

    /**
     * @param StaticEntityRepository<AppCmsMigrationMappingCollection> $repository
     */
    private function createPersister(StaticEntityRepository $repository, ?CmsMigrationMappingRegistry $registry = null): CmsMigrationMappingPersister
    {
        $connection = static::createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $write): mixed => $write($connection));

        $loader = new YamlCmsMigrationMappingLoader(
            new CmsMigrationMappingValidator(new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class))),
            new CmsMigrationMappingSerializer(),
            new StaticEntityRepository([new AppCollection()]),
            new StaticSourceResolver(),
            [],
            'prod',
        );

        return new CmsMigrationMappingPersister($repository, $loader, $registry ?? new CmsMigrationMappingRegistry([]), $connection, new LockFactory(new InMemoryStore()));
    }

    private function createContext(string $appDirectory): AppPersistContext
    {
        $app = new AppEntity();
        $app->setId('app-id');
        $app->setName('AcmeApp');

        return new AppPersistContext(
            static::createStub(Manifest::class),
            $app,
            Context::createDefaultContext(),
            new Filesystem($appDirectory),
            'en-GB',
        );
    }
}
