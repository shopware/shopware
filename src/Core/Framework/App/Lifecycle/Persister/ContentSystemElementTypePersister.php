<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Lifecycle\Persister;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Shopware\Core\Framework\App\Aggregate\AppContentSystemElementType\AppContentSystemElementTypeCollection;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Lifecycle\Context\AppPersistContext;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\ResolvedElementTypeSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\YamlTypeLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Serialization\ElementTypeSpecificationSerializer;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\ElementTypeCollisionDetector;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContentReferenceValidator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Lock\LockFactory;

/**
 * Sole write path for app element types into the database. Called during app
 * install, update, and uninstall. DatabaseTypeLoader is the read-side counterpart.
 *
 * @internal
 */
#[Package('framework')]
class ContentSystemElementTypePersister
{
    private const TYPES_DIRECTORY = 'Resources/content-system/types';

    /**
     * @param EntityRepository<AppContentSystemElementTypeCollection> $contentElementTypeRepository
     */
    public function __construct(
        private readonly EntityRepository $contentElementTypeRepository,
        private readonly YamlTypeLoader $loader,
        private readonly ElementTypeCollisionDetector $collisionDetector,
        private readonly AbstractContentSystemElementTypeRegistry $registry,
        private readonly ElementTypeSpecificationSerializer $serializer,
        private readonly Connection $connection,
        private readonly LockFactory $lockFactory,
        private readonly AbstractContentSystemLayoutPresetRegistry $presetRegistry,
        private readonly SlotDefaultContentReferenceValidator $defaultContentValidator,
    ) {
    }

    /**
     * Syncs app element types to DB: validates names against registry + inactive types and default slot content
     * against the registered types, then upserts changed / deletes removed types. Invalidates the registry cache
     * only when changes were written. The layout preset cache is invalidated with it,
     * because compiled preset payloads depend on the element types' translatable flags.
     */
    public function persist(AppPersistContext $context): void
    {
        $appId = $context->app->getId();

        $resolvedDtos = $this->loadDtos($context);

        // Serialize concurrent same-app persists so the delta is never computed from a stale snapshot.
        $lock = $this->lockFactory->createLock('content_system_element_type_persist_' . $appId, 15.0);
        $lock->acquire(true);

        try {
            $existing = $this->getExistingTypes($appId, $context->context);

            if ($resolvedDtos === [] && $existing->count() === 0) {
                return;
            }

            if ($resolvedDtos !== []) {
                $proposedNames = $this->buildProposedNames($resolvedDtos);
                $inactiveNames = $this->loadInactiveAppTypeNames($appId, $context->context);

                // Exclude own source to prevent self-collision when updating existing types
                $this->collisionDetector->validate(
                    $proposedNames,
                    'app:' . $context->app->getName(),
                    $inactiveNames,
                );
                $this->assertDefaultContentResolvable($resolvedDtos, 'app:' . $context->app->getName());
            }

            $upserts = $this->buildUpserts($resolvedDtos, $existing, $context);
            $deleteIds = $this->buildDeletes($resolvedDtos, $existing);

            // Upsert and delete are one atomic unit so a partial failure cannot leave a half-synced type set.
            $this->connection->transactional(function () use ($upserts, $deleteIds, $context): void {
                if ($upserts !== []) {
                    try {
                        $this->contentElementTypeRepository->upsert($upserts, $context->context);
                    } catch (UniqueConstraintViolationException $e) {
                        throw AppException::contentSystemElementTypeDuplicate(
                            array_column($upserts, 'name'),
                            'app:' . $context->app->getName(),
                            $e,
                        );
                    }
                }

                if ($deleteIds !== []) {
                    $this->contentElementTypeRepository->delete($deleteIds, $context->context);
                }
            });

            // Keep invalidation inside the lock and after commit so no concurrent persist can repopulate stale data.
            if ($upserts !== [] || $deleteIds !== []) {
                $this->registry->invalidate();
                $this->presetRegistry->invalidate();
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Wraps ContentSystemException into AppException to match the app lifecycle's error boundary.
     *
     * @return list<ResolvedElementTypeSpecificationDto>
     */
    private function loadDtos(AppPersistContext $context): array
    {
        $typesDir = $context->appFilesystem->path(self::TYPES_DIRECTORY);

        try {
            return $this->loader->loadDtosFromDirectory(
                $typesDir,
                'app:' . $context->app->getName(),
                $context->app->getName(),
            );
        } catch (ContentSystemException $e) {
            throw AppException::contentSystemElementTypeLoadFailed(self::TYPES_DIRECTORY, $e->getMessage(), $e);
        }
    }

    /**
     * The registry drops an app's unresolvable default content at runtime, because another app's lifecycle can break
     * it later; the app's own install or update must not, so it fails here against the types registered now.
     *
     * @param list<ResolvedElementTypeSpecificationDto> $resolvedDtos
     */
    private function assertDefaultContentResolvable(array $resolvedDtos, string $source): void
    {
        $types = array_filter(
            $this->registry->all(),
            static fn (ContentSystemElementTypeSpecification $type): bool => $type->source() !== $source,
        );

        foreach ($resolvedDtos as $resolvedDto) {
            $types[$resolvedDto->name] = $resolvedDto->toSpecification();
        }

        $violations = $this->defaultContentValidator->validate(
            $types,
            array_map(static fn (ResolvedElementTypeSpecificationDto $resolvedDto): string => $resolvedDto->name, $resolvedDtos),
        );

        if ($violations !== []) {
            throw AppException::contentSystemElementTypeLoadFailed(self::TYPES_DIRECTORY, $violations[0]->message);
        }
    }

    private function getExistingTypes(string $appId, Context $context): AppContentSystemElementTypeCollection
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('appId', $appId));

        return $this->contentElementTypeRepository->search($criteria, $context)->getEntities();
    }

    /**
     * @param list<ResolvedElementTypeSpecificationDto> $resolvedDtos
     *
     * @return array<string, string>
     */
    private function buildProposedNames(array $resolvedDtos): array
    {
        $names = [];

        foreach ($resolvedDtos as $dto) {
            $names[$dto->name] = $dto->source;
        }

        return $names;
    }

    /**
     * @return array<string, string> name => 'app:<AppName>' source label
     */
    private function loadInactiveAppTypeNames(string $excludeAppId, Context $context): array
    {
        $criteria = new Criteria();
        // Types of inactive apps still occupy name space; exclude the current app's own types
        $criteria->addFilter(new EqualsFilter('app.active', false));
        $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('appId', $excludeAppId)]));
        $criteria->addAssociation('app');

        /** @var AppContentSystemElementTypeCollection $entities */
        $entities = $this->contentElementTypeRepository->search($criteria, $context)->getEntities();

        $names = [];

        foreach ($entities as $entity) {
            $app = $entity->getApp();
            if ($app === null) {
                continue;
            }

            $names[$entity->getName()] = 'app:' . $app->getName();
        }

        return $names;
    }

    /**
     * Skips unchanged types (hash match) to avoid unnecessary writes on repeated installs/updates.
     *
     * @param list<ResolvedElementTypeSpecificationDto> $resolvedDtos
     *
     * @return list<array<string, mixed>>
     */
    private function buildUpserts(
        array $resolvedDtos,
        AppContentSystemElementTypeCollection $existing,
        AppPersistContext $context,
    ): array {
        $existingByName = [];
        foreach ($existing as $entity) {
            $existingByName[$entity->getName()] = $entity;
        }

        $upserts = [];

        foreach ($resolvedDtos as $resolvedDto) {
            $normalized = $this->serializer->normalize($resolvedDto->dto);
            $hash = Hasher::hash(json_encode($normalized, \JSON_THROW_ON_ERROR));
            $existingEntity = $existingByName[$resolvedDto->name] ?? null;

            if ($existingEntity !== null && $existingEntity->getHash() === $hash) {
                continue;
            }

            $upserts[] = [
                'id' => $existingEntity?->getId() ?? Uuid::randomHex(),
                'name' => $resolvedDto->name,
                'schema' => $normalized,
                'hash' => $hash,
                'appId' => $context->app->getId(),
            ];
        }

        return $upserts;
    }

    /**
     * @param list<ResolvedElementTypeSpecificationDto> $resolvedDtos
     *
     * @return list<array{id: string}>
     */
    private function buildDeletes(array $resolvedDtos, AppContentSystemElementTypeCollection $existing): array
    {
        $processedNames = [];
        foreach ($resolvedDtos as $dto) {
            $processedNames[$dto->name] = true;
        }

        $deleteIds = [];
        foreach ($existing as $existingEntity) {
            if (!isset($processedNames[$existingEntity->getName()])) {
                $deleteIds[] = ['id' => $existingEntity->getId()];
            }
        }

        return $deleteIds;
    }
}
