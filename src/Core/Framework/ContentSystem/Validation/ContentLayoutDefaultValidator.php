<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Validation;

use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutDefaultReader;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeleteEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\Event\BeforeSystemConfigChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The default-layout gate, the system-config counterpart of the entity-assignment gate: a default layout config value
 * must name an existing layout whose immutable root source matches the key's entity type, and a layout that is a
 * default in any sales channel cannot be deleted. A null value unsets the default. The guarded keys are the ones the
 * assignment definitions declare through `getContentLayoutDefaultConfigKey()`, the same hook resolution reads; the
 * {@see ContentLayoutAssignableIndex} collects them, and the {@see ContentLayoutDefaultReader} reads the defaults.
 *
 * @internal
 */
#[Package('framework')]
class ContentLayoutDefaultValidator implements EventSubscriberInterface
{
    public function __construct(
        private readonly ContentLayoutAssignableIndex $assignableIndex,
        private readonly ContentLayoutDefaultReader $defaultReader,
        private readonly LayoutRootSourceReader $rootSourceReader,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            BeforeSystemConfigChangedEvent::class => 'validateDefaultChange',
            EntityDeleteEvent::class => 'validateDeletion',
        ];
    }

    public function validateDefaultChange(BeforeSystemConfigChangedEvent $event): void
    {
        $expected = $this->assignableIndex->getDefaultConfigKeys()[$event->getKey()] ?? null;
        $layoutId = $event->getValue();

        if ($expected === null || $layoutId === null || $layoutId === '') {
            return;
        }

        if (!\is_string($layoutId)) {
            throw ContentSystemException::contentLayoutNotFound((string) json_encode($layoutId));
        }

        $rootSource = $this->rootSourceReader->rootSources([$layoutId], [])[$layoutId] ?? null;

        if ($rootSource === null) {
            throw ContentSystemException::contentLayoutNotFound($layoutId);
        }

        if ($rootSource !== $expected) {
            throw ContentSystemException::rootSourceAssignmentMismatch($rootSource, $expected);
        }
    }

    public function validateDeletion(EntityDeleteEvent $event): void
    {
        $layoutIds = array_filter($event->getIds(ContentLayoutDefinition::ENTITY_NAME), '\is_string');

        if ($layoutIds === []) {
            return;
        }

        $defaults = $this->defaultReader->getDefaultLayoutIds();
        $defaultLayoutIds = array_values(array_filter(
            $layoutIds,
            static fn (string $layoutId): bool => \in_array(strtolower($layoutId), $defaults, true),
        ));

        if ($defaultLayoutIds !== []) {
            throw ContentSystemException::layoutIsDefault(...$defaultLayoutIds);
        }
    }
}
