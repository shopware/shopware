<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Lifecycle\Persister;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Aggregate\AppContentSystemLayoutPreset\AppContentSystemLayoutPresetCollection;
use Shopware\Core\Framework\App\Aggregate\AppContentSystemLayoutPreset\AppContentSystemLayoutPresetEntity;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Lifecycle\Context\AppPersistContext;
use Shopware\Core\Framework\App\Lifecycle\Persister\ContentSystemLayoutPresetPersister;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\ContentSystemLayoutPresetAppLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\DatabaseLayoutPresetLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\YamlLayoutPresetLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Serialization\LayoutPresetSpecificationSerializer;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Specification\Dto\LayoutPresetSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Validation\ContentSystemLayoutPresetValidator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\Framework\Util\StaticFilesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentSystemLayoutPresetPersister::class)]
class ContentSystemLayoutPresetPersisterTest extends TestCase
{
    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
    }

    #[TestDox('inserts a new preset with the normalized authoring data as schema')]
    public function testInsertsNewPresetWhenNoneExist(): void
    {
        $dto = $this->dto('Hero');

        $repo = StaticEntityRepository::of(AppContentSystemLayoutPresetCollection::class, [
            static function (Criteria $criteria, Context $context): AppContentSystemLayoutPresetCollection {
                static::assertCount(1, $criteria->getFilters());
                $filter = $criteria->getFilters()[0];
                static::assertInstanceOf(EqualsFilter::class, $filter);
                static::assertSame('appId', $filter->getField());

                return new AppContentSystemLayoutPresetCollection();
            },
        ]);

        $persister = $this->buildPersister($repo, $this->dtoLoader(['DemoApp:Hero' => $dto]));
        $persister->persist($this->buildContext());

        static::assertCount(1, $repo->upserts);
        $payload = $repo->upserts[0][0];

        static::assertSame('DemoApp:Hero', $payload['name']);
        static::assertSame($this->normalize($dto), $payload['schema']);
        static::assertSame($this->ids->get('app'), $payload['appId']);
        static::assertIsString($payload['id']);
        static::assertIsString($payload['hash']);
        static::assertSame([], $repo->deletes);
    }

    #[TestDox('stores the root associations in the schema and upserts a preset whose list changed')]
    public function testStoresRootAssociationsAndUpsertsWhenTheListChanges(): void
    {
        $before = new LayoutPresetSpecificationDto('Hero', 'A preset.', 'regular-star', [], []);
        $after = new LayoutPresetSpecificationDto('Hero', 'A preset.', 'regular-star', [], ['manufacturer.media', 'media.media']);

        $repo = new StaticEntityRepository([
            new AppContentSystemLayoutPresetCollection([$this->existingEntity('preset-hero', 'DemoApp:Hero', $this->hashOf($before))]),
        ]);

        $this->buildPersister($repo, $this->dtoLoader(['DemoApp:Hero' => $after]))->persist($this->buildContext());

        static::assertCount(1, $repo->upserts);
        static::assertSame(['manufacturer.media', 'media.media'], $repo->upserts[0][0]['schema']['rootAssociations']);
    }

    #[TestDox('skips the upsert when the stored hash covers the same root associations')]
    public function testSkipsUpsertWhenTheStoredHashCoversTheSameRootAssociations(): void
    {
        $dto = new LayoutPresetSpecificationDto('Hero', 'A preset.', 'regular-star', [], ['manufacturer.media']);

        $repo = new StaticEntityRepository([
            new AppContentSystemLayoutPresetCollection([$this->existingEntity('preset-hero', 'DemoApp:Hero', $this->hashOf($dto))]),
        ]);

        $this->buildPersister($repo, $this->dtoLoader(['DemoApp:Hero' => $dto]))->persist($this->buildContext());

        static::assertSame([], $repo->upserts);
    }

    #[TestDox('updates an existing preset when its hash changes, reusing the row id')]
    #[Group('spec:ES-PRESETS-010')]
    public function testUpdatesExistingPresetWhenHashChanges(): void
    {
        $existing = $this->existingEntity('preset-hero', 'DemoApp:Hero', 'outdated-hash');

        $repo = new StaticEntityRepository([
            new AppContentSystemLayoutPresetCollection([$existing]),
        ]);

        $persister = $this->buildPersister($repo, $this->dtoLoader(['DemoApp:Hero' => $this->dto('Hero')]));
        $persister->persist($this->buildContext());

        static::assertCount(1, $repo->upserts);
        $payload = $repo->upserts[0][0];

        static::assertSame($this->ids->get('preset-hero'), $payload['id']);
        static::assertSame('DemoApp:Hero', $payload['name']);
        static::assertNotSame('outdated-hash', $payload['hash']);
    }

    #[TestDox('skips the upsert when the stored hash matches the current data')]
    public function testSkipsUpsertWhenHashMatches(): void
    {
        $dto = $this->dto('Hero');

        $existing = $this->existingEntity('preset-hero', 'DemoApp:Hero', $this->hashOf($dto));

        $repo = new StaticEntityRepository([
            new AppContentSystemLayoutPresetCollection([$existing]),
        ]);

        $persister = $this->buildPersister($repo, $this->dtoLoader(['DemoApp:Hero' => $dto]));
        $persister->persist($this->buildContext());

        static::assertSame([], $repo->upserts);
        static::assertSame([], $repo->deletes);
    }

    #[TestDox('deletes stored presets that are no longer shipped by the app, and invalidates the registry')]
    #[Group('spec:ES-PRESETS-010')]
    public function testDeletesPresetsNotPresentInFiles(): void
    {
        $obsolete = $this->existingEntity('preset-old', 'DemoApp:Old', 'hash');

        $repo = new StaticEntityRepository([
            new AppContentSystemLayoutPresetCollection([$obsolete]),
        ]);

        $registry = static::createMock(AbstractContentSystemLayoutPresetRegistry::class);
        $registry->expects($this->once())->method('invalidate');

        $persister = $this->buildPersister($repo, $this->dtoLoader([]), $registry);
        $persister->persist($this->buildContext());

        static::assertSame([], $repo->upserts);
        static::assertCount(1, $repo->deletes);
        static::assertSame([['id' => $this->ids->get('preset-old')]], $repo->deletes[0]);
    }

    #[TestDox('upserts only the changed preset when multiple exist and one hash matches')]
    public function testUpsertsOnlyChangedPresetWhenMultipleExist(): void
    {
        $unchanged = $this->dto('Hero');

        $existingHero = $this->existingEntity('preset-hero', 'DemoApp:Hero', $this->hashOf($unchanged));
        $existingBanner = $this->existingEntity('preset-banner', 'DemoApp:Banner', 'outdated-hash');

        $repo = new StaticEntityRepository([
            new AppContentSystemLayoutPresetCollection([$existingHero, $existingBanner]),
        ]);

        $registry = static::createMock(AbstractContentSystemLayoutPresetRegistry::class);
        $registry->expects($this->once())->method('invalidate');

        $loader = $this->dtoLoader([
            'DemoApp:Hero' => $unchanged,
            'DemoApp:Banner' => $this->dto('Banner'),
        ]);

        $persister = $this->buildPersister($repo, $loader, $registry);
        $persister->persist($this->buildContext());

        static::assertCount(1, $repo->upserts);
        $payload = $repo->upserts[0][0];

        static::assertSame($this->ids->get('preset-banner'), $payload['id']);
        static::assertSame('DemoApp:Banner', $payload['name']);
        static::assertSame([], $repo->deletes);
    }

    #[TestDox('returns early without touching the repository when the app ships and stores no presets')]
    public function testEarlyReturnWhenBothEmpty(): void
    {
        $repo = new StaticEntityRepository([
            new AppContentSystemLayoutPresetCollection(),
        ]);

        $registry = static::createMock(AbstractContentSystemLayoutPresetRegistry::class);
        $registry->expects($this->never())->method('invalidate');

        $persister = $this->buildPersister($repo, $this->dtoLoader([]), $registry);
        $persister->persist($this->buildContext());

        static::assertSame([], $repo->upserts);
        static::assertSame([], $repo->deletes);
    }

    #[TestDox('holds the per-app lock from the existing-state read through cache invalidation')]
    public function testHoldsLockAroundReconciliationAndInvalidation(): void
    {
        $lockHeld = false;

        $lock = static::createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(true)->willReturnCallback(
            static function () use (&$lockHeld): bool {
                $lockHeld = true;

                return true;
            }
        );
        $lock->expects($this->once())->method('release')->willReturnCallback(
            static function () use (&$lockHeld): void {
                static::assertTrue($lockHeld);
                $lockHeld = false;
            }
        );

        $lockFactory = static::createMock(LockFactory::class);
        $lockFactory->expects($this->once())
            ->method('createLock')
            ->with('content_system_layout_preset_persist_' . $this->ids->get('app'), 15.0)
            ->willReturn($lock);

        $repo = StaticEntityRepository::of(AppContentSystemLayoutPresetCollection::class, [
            static function (Criteria $criteria, Context $context) use (&$lockHeld): AppContentSystemLayoutPresetCollection {
                static::assertTrue($lockHeld);

                return new AppContentSystemLayoutPresetCollection();
            },
        ]);

        $registry = static::createMock(AbstractContentSystemLayoutPresetRegistry::class);
        $registry->expects($this->once())->method('invalidate')->willReturnCallback(
            static function () use (&$lockHeld): void {
                static::assertTrue($lockHeld);
            }
        );

        $this->buildPersister($repo, $this->dtoLoader(['DemoApp:Hero' => $this->dto('Hero')]), $registry, lockFactory: $lockFactory)
            ->persist($this->buildContext());

        static::assertFalse($lockHeld);
    }

    #[TestDox('releases the lock and leaves the cache untouched when the transaction fails')]
    public function testReleasesLockWhenTransactionFails(): void
    {
        $failure = new \RuntimeException('transaction failed');

        $connection = static::createStub(Connection::class);
        $connection->method('transactional')->willThrowException($failure);

        $lock = static::createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(true)->willReturn(true);
        $lock->expects($this->once())->method('release');

        $lockFactory = static::createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $registry = static::createMock(AbstractContentSystemLayoutPresetRegistry::class);
        $registry->expects($this->never())->method('invalidate');

        $repo = new StaticEntityRepository([
            new AppContentSystemLayoutPresetCollection(),
        ]);

        $this->expectExceptionObject($failure);
        $this->buildPersister(
            $repo,
            $this->dtoLoader(['DemoApp:Hero' => $this->dto('Hero')]),
            $registry,
            connection: $connection,
            lockFactory: $lockFactory,
        )->persist($this->buildContext());
    }

    #[TestDox('wraps a loader ContentSystemException as an AppException')]
    public function testThrowsAppExceptionWhenLoaderFails(): void
    {
        $loaderException = ContentSystemException::layoutPresetsInvalid(new ConstraintViolationList());

        $loader = static::createStub(YamlLayoutPresetLoader::class);
        $loader->method('loadDtosFromDirectory')->willThrowException($loaderException);

        $repo = StaticEntityRepository::of(AppContentSystemLayoutPresetCollection::class, []);

        $persister = $this->buildPersister($repo, $loader);

        try {
            $persister->persist($this->buildContext());
            static::fail('Expected app validation to reject the definition.');
        } catch (AppException $exception) {
            static::assertSame(400, $exception->getStatusCode());
            static::assertSame(AppException::CONTENT_SYSTEM_LAYOUT_PRESET_LOAD_FAILED, $exception->getErrorCode());
            static::assertSame($loaderException, $exception->getPrevious());
        }
    }

    #[TestDox('rejects an app preset with an unresolvable reference before persisting anything')]
    #[Group('spec:ES-PRESETS-012')]
    public function testRejectsUnresolvablePresetReference(): void
    {
        $loader = $this->dtoLoader([
            'DemoApp:Hero' => new LayoutPresetSpecificationDto('Hero', 'A preset.', 'regular-star', [['preset' => 'Sw:ProductReviewz']], []),
        ]);

        $repo = StaticEntityRepository::of(AppContentSystemLayoutPresetCollection::class, []);

        try {
            $this->buildPersister($repo, $loader)->persist($this->buildContext());
            static::fail('Expected app validation to reject the preset reference.');
        } catch (AppException $exception) {
            static::assertSame(400, $exception->getStatusCode());
            static::assertSame(AppException::CONTENT_SYSTEM_LAYOUT_PRESET_LOAD_FAILED, $exception->getErrorCode());
            static::assertStringContainsString('references unknown preset "Sw:ProductReviewz"', $exception->getMessage());
        }

        static::assertSame([], $repo->upserts);
    }

    #[TestDox('wraps a UniqueConstraintViolationException as an AppException on concurrent id collision')]
    public function testWrapsUniqueConstraintViolationAsAppException(): void
    {
        $loader = $this->dtoLoader(['DemoApp:Hero' => $this->dto('Hero')]);

        $dbalException = static::createStub(UniqueConstraintViolationException::class);

        $emptyResult = new EntitySearchResult(
            'app_content_system_layout_preset',
            0,
            new AppContentSystemLayoutPresetCollection(),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $repo = static::createStub(EntityRepository::class);
        $repo->method('search')->willReturn($emptyResult);
        $repo->method('upsert')->willThrowException($dbalException);

        $persister = new ContentSystemLayoutPresetPersister(
            $repo,
            new ContentSystemLayoutPresetAppLoader($loader, static::createStub(DatabaseLayoutPresetLoader::class), new ContentSystemLayoutPresetValidator()),
            new LayoutPresetSpecificationSerializer(),
            static::createStub(AbstractContentSystemLayoutPresetRegistry::class),
            $this->runTransactionStub(),
            new LockFactory(new InMemoryStore()),
        );

        try {
            $persister->persist($this->buildContext());
            static::fail('Expected AppException was not thrown');
        } catch (AppException $e) {
            static::assertSame(AppException::CONTENT_SYSTEM_LAYOUT_PRESET_DUPLICATE, $e->getErrorCode());
            static::assertStringContainsString('DemoApp:Hero', $e->getMessage());
            static::assertStringContainsString('app:DemoApp', $e->getMessage());
            static::assertSame($dbalException, $e->getPrevious());
        }
    }

    private function dto(string $name): LayoutPresetSpecificationDto
    {
        return new LayoutPresetSpecificationDto($name, 'A preset.', 'regular-star', [], []);
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(LayoutPresetSpecificationDto $dto): array
    {
        return (new LayoutPresetSpecificationSerializer())->normalize($dto);
    }

    private function hashOf(LayoutPresetSpecificationDto $dto): string
    {
        return Hasher::hash(json_encode($this->normalize($dto), \JSON_THROW_ON_ERROR));
    }

    private function existingEntity(string $idKey, string $name, string $hash): AppContentSystemLayoutPresetEntity
    {
        $entity = new AppContentSystemLayoutPresetEntity();
        $entity->setId($this->ids->create($idKey));
        $entity->setName($name);
        $entity->setSchema([]);
        $entity->setHash($hash);
        $entity->setAppId($this->ids->get('app'));

        return $entity;
    }

    /**
     * @param array<string, LayoutPresetSpecificationDto> $dtos
     */
    private function dtoLoader(array $dtos): YamlLayoutPresetLoader
    {
        $loader = static::createStub(YamlLayoutPresetLoader::class);
        $loader->method('loadDtosFromDirectory')->willReturn($dtos);

        return $loader;
    }

    /**
     * @param StaticEntityRepository<AppContentSystemLayoutPresetCollection> $repo
     */
    private function buildPersister(
        StaticEntityRepository $repo,
        YamlLayoutPresetLoader $loader,
        ?AbstractContentSystemLayoutPresetRegistry $registry = null,
        ?Connection $connection = null,
        ?LockFactory $lockFactory = null,
    ): ContentSystemLayoutPresetPersister {
        return new ContentSystemLayoutPresetPersister(
            $repo,
            new ContentSystemLayoutPresetAppLoader($loader, static::createStub(DatabaseLayoutPresetLoader::class), new ContentSystemLayoutPresetValidator()),
            new LayoutPresetSpecificationSerializer(),
            $registry ?? static::createStub(AbstractContentSystemLayoutPresetRegistry::class),
            $connection ?? $this->runTransactionStub(),
            $lockFactory ?? new LockFactory(new InMemoryStore()),
        );
    }

    private function runTransactionStub(): Connection
    {
        $connection = static::createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(static function (\Closure $work): null {
            $work();

            return null;
        });

        return $connection;
    }

    private function buildContext(): AppPersistContext
    {
        $app = new AppEntity();
        $app->setId($this->ids->get('app'));
        $app->setName('DemoApp');

        return new AppPersistContext(
            manifest: static::createStub(Manifest::class),
            app: $app,
            context: Context::createDefaultContext(),
            appFilesystem: new StaticFilesystem(),
            defaultLocale: 'en-GB',
        );
    }
}
