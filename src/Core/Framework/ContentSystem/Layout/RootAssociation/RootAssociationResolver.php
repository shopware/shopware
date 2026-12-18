<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\RootAssociation;

use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;

/**
 * Decides whether root association paths resolve against the entity behind a root source. Every segment, starting
 * at that entity's definition, must name an association field; a many-to-many segment continues at its target
 * definition, every other association at its reference definition.
 *
 * The walk starts at the sales-channel definition when one is registered for the entity, because a render loads
 * the page entity through the sales-channel repository then, and the base definition otherwise. Only an entity
 * root source resolves anything: for `none`, a section, an unregistered or a missing root source, every path is
 * unresolvable.
 *
 * @internal
 */
#[Package('framework')]
final readonly class RootAssociationResolver
{
    public function __construct(
        private RootSourceRegistry $rootSources,
        private DefinitionInstanceRegistry $definitions,
        private SalesChannelDefinitionInstanceRegistry $salesChannelDefinitions,
    ) {
    }

    /**
     * The paths of `$paths` that do not resolve, in their order.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public function unresolvable(?string $rootSource, array $paths): array
    {
        if ($rootSource === null || !\in_array($rootSource, $this->rootSources->entityRootSources(), true)) {
            return $paths;
        }

        $definition = $this->salesChannelDefinitions->has($rootSource)
            ? $this->salesChannelDefinitions->getByEntityName($rootSource)
            : $this->definitions->getByEntityName($rootSource);

        return array_values(array_filter(
            $paths,
            fn (string $path): bool => !$this->resolves($definition, explode('.', $path)),
        ));
    }

    /**
     * @param list<string> $segments
     */
    private function resolves(EntityDefinition $definition, array $segments): bool
    {
        foreach ($segments as $segment) {
            $field = $definition->getField($segment);

            if (!$field instanceof AssociationField) {
                return false;
            }

            $definition = $field instanceof ManyToManyAssociationField
                ? $field->getToManyReferenceDefinition()
                : $field->getReferenceDefinition();
        }

        return true;
    }
}
