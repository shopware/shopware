<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Event;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\System\SalesChannel\Entity\PartialSalesChannelEntityLoadedEvent;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelEntityLoadedEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
#[Package('framework')]
class EntityLoadedEventFactory
{
    public function __construct(private readonly DefinitionInstanceRegistry $registry)
    {
    }

    /**
     * @param array<mixed> $entities
     */
    public function create(array $entities, Context $context): EntityLoadedContainerEvent
    {
        $mapping = $this->collectByEntityName($entities);

        $generator = static fn (EntityDefinition $definition, array $entities): EntityLoadedEvent => new EntityLoadedEvent($definition, $entities, $context);

        return $this->buildEvents($mapping, $generator, $context);
    }

    /**
     * @param array<mixed> $entities
     */
    public function createPartial(array $entities, Context $context): EntityLoadedContainerEvent
    {
        $mapping = $this->collectByEntityName($entities);

        $generator = static fn (EntityDefinition $definition, array $entities): PartialEntityLoadedEvent => new PartialEntityLoadedEvent($definition, $entities, $context);

        return $this->buildEvents($mapping, $generator, $context);
    }

    /**
     * @param array<mixed> $entities
     *
     * @return EntityLoadedContainerEvent[]
     */
    public function createForSalesChannel(array $entities, SalesChannelContext $context): array
    {
        $mapping = $this->collectByEntityName($entities);

        $generator = static fn (EntityDefinition $definition, array $entities): EntityLoadedEvent => new EntityLoadedEvent($definition, $entities, $context->getContext());

        $salesGenerator = static fn (EntityDefinition $definition, array $entities): SalesChannelEntityLoadedEvent => new SalesChannelEntityLoadedEvent($definition, $entities, $context);

        return [
            $this->buildEvents($mapping, $generator, $context->getContext()),
            $this->buildEvents($mapping, $salesGenerator, $context->getContext()),
        ];
    }

    /**
     * @param array<mixed> $entities
     *
     * @return EntityLoadedContainerEvent[]
     */
    public function createPartialForSalesChannel(array $entities, SalesChannelContext $context): array
    {
        $mapping = $this->collectByEntityName($entities);

        $generator = static fn (EntityDefinition $definition, array $entities): PartialEntityLoadedEvent => new PartialEntityLoadedEvent($definition, $entities, $context->getContext());

        $salesGenerator = static fn (EntityDefinition $definition, array $entities): PartialSalesChannelEntityLoadedEvent => new PartialSalesChannelEntityLoadedEvent($definition, $entities, $context);

        return [
            $this->buildEvents($mapping, $generator, $context->getContext()),
            $this->buildEvents($mapping, $salesGenerator, $context->getContext()),
        ];
    }

    /**
     * @param array<string, list<Entity>> $mapping
     */
    private function buildEvents(array $mapping, \Closure $generator, Context $context): EntityLoadedContainerEvent
    {
        $events = [];
        foreach ($mapping as $name => $entities) {
            $definition = $this->registry->getByEntityName($name);

            $events[] = $generator($definition, $entities);
        }

        return new EntityLoadedContainerEvent($context, $events);
    }

    /**
     * @param array<mixed> $entities
     *
     * @return array<string, list<Entity>>
     */
    private function collectByEntityName(array $entities): array
    {
        $mapping = [];
        $visited = [];
        $this->recursion($entities, $mapping, $visited);

        return $mapping;
    }

    /**
     * @param array<mixed> $entities
     * @param array<string, list<Entity>> $mapping
     * @param array<int, true> $visited
     */
    private function recursion(array $entities, array &$mapping, array &$visited): void
    {
        foreach ($entities as $entity) {
            if (!$entity instanceof Entity && !$entity instanceof EntityCollection) {
                continue;
            }

            if ($entity instanceof EntityCollection) {
                $this->recursion($entity->getElements(), $mapping, $visited);
            } else {
                $this->map($entity, $mapping, $visited);
            }
        }
    }

    /**
     * @param array<string, list<Entity>> $mapping
     * @param array<int, true> $visited
     */
    private function map(Entity $entity, array &$mapping, array &$visited): void
    {
        // The DAL assigns one object to every entity that references the same to-one association, so a shared entity
        // and everything below it would otherwise be walked, and put into the events, once per reference.
        $objectId = spl_object_id($entity);
        if (isset($visited[$objectId])) {
            return;
        }
        $visited[$objectId] = true;

        $internalEntityName = $entity->getInternalEntityName() ?? '';
        $mapping[$internalEntityName][] = $entity;

        foreach ($entity->getVars() as $value) {
            if ($value instanceof Entity) {
                $this->map($value, $mapping, $visited);

                continue;
            }

            if ($value instanceof Collection) {
                $value = $value->getElements();
            }
            if (!\is_array($value)) {
                continue;
            }

            $this->recursion($value, $mapping, $visited);
        }
    }
}
