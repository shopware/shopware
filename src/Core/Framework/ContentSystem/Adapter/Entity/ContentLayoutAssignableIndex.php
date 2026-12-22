<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Adapter\Entity;

use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;

/**
 * The assignment definitions, which assign layouts to the entities of one entity type, by that entity type. A service
 * that needs to know where a layout can be assigned, or which config key holds the default layout of an entity type,
 * asks here instead of keeping a list of its own, so a new assignment definition is known to all of them.
 *
 * The set is computed once, on the first read, from the definitions of the {@see DefinitionInstanceRegistry}: a
 * request that builds the index but never reads it, such as one that deletes an entity without a layout, does not pay
 * for it. The container registers every assignment definition, so the set does not change while the container lives,
 * and each later read only looks it up. The stored default layouts are read by {@see ContentLayoutDefaultReader}.
 *
 * The Layout overview of the Experience Studio lists only the kinds that the core decided on in
 * {@see \Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewKind}, and takes their tables and
 * default config keys from here. A new assignment definition needs a kind there; a test fails until it has one.
 *
 * @internal
 */
#[Package('framework')]
class ContentLayoutAssignableIndex
{
    /**
     * @var array<string, AbstractContentLayoutAssignableDefinition>|null
     */
    private ?array $definitions = null;

    /**
     * @var array<string, string>|null
     */
    private ?array $entityTypesByDefaultConfigKey = null;

    public function __construct(private readonly DefinitionInstanceRegistry $definitionRegistry)
    {
    }

    /**
     * @return array<string, AbstractContentLayoutAssignableDefinition> keyed by the entity type, which is the root
     *                                                                  source of the layouts assigned to its entities
     */
    public function getDefinitions(): array
    {
        return $this->definitions ??= $this->collectDefinitions();
    }

    public function getDefinition(string $entityType): ?AbstractContentLayoutAssignableDefinition
    {
        return $this->getDefinitions()[$entityType] ?? null;
    }

    /**
     * @return array<string, string> the entity type each default layout config key is the default for, keyed by the key
     */
    public function getDefaultConfigKeys(): array
    {
        if ($this->entityTypesByDefaultConfigKey !== null) {
            return $this->entityTypesByDefaultConfigKey;
        }

        $entityTypesByDefaultConfigKey = [];
        foreach ($this->getDefinitions() as $entityType => $definition) {
            $key = $definition->getContentLayoutDefaultConfigKey();

            if ($key !== null) {
                $entityTypesByDefaultConfigKey[$key] = $entityType;
            }
        }

        return $this->entityTypesByDefaultConfigKey = $entityTypesByDefaultConfigKey;
    }

    /**
     * @return array<string, AbstractContentLayoutAssignableDefinition>
     */
    private function collectDefinitions(): array
    {
        $definitions = [];
        foreach ($this->definitionRegistry->getDefinitions() as $definition) {
            if ($definition instanceof AbstractContentLayoutAssignableDefinition) {
                $definitions[$definition->getContentLayoutEntityType()] = $definition;
            }
        }

        return $definitions;
    }
}
