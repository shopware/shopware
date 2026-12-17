<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping;

use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\RootSourceConfigMap;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\BindingSpecification;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\Log\Package;

/**
 * The root associations an admitted whole-field mapping needs: its candidate's associations and, for a whole-entity
 * root mapping, the associations the property's default specification declares.
 *
 * A whole-entity root mapping is a root mapping whose source has no path. It contributes the default
 * specification's `associations` only when the source id is the entity the property's default specification entry
 * is wired to. The entry's config is read as collapsed for the root source, so a root-source-scoped `entity` or
 * `associations` value takes its entry for that root source, and an entry scoped away from the root source
 * contributes nothing, as the default cannot bind there. A property without a default specification, or whose
 * entry declares no associations, contributes nothing; a type with more than one default specification throws, as
 * a mutation that applies it does. The result keeps the first occurrence of each path, candidate associations
 * first.
 *
 * @internal
 */
#[Package('framework')]
final readonly class MappingAssociationResolver
{
    public function __construct(
        private AbstractContentSystemMappingCandidateRegistry $candidateRegistry,
        private AbstractContentSystemBindingSpecificationRegistry $bindingRegistry,
    ) {
    }

    /**
     * Called only for an admitted mapping, so a source the root source's catalogue does not offer is a fault.
     *
     * @return list<string>
     */
    public function forWholeFieldMapping(string $component, string $propertyKey, MappingSourceReference $source, string $rootSource): array
    {
        $candidate = $this->candidateRegistry->forRootSource($rootSource)[$source->displayName()] ?? null;

        if ($candidate === null || !$candidate->source->isSameAs($source)) {
            throw ContentSystemException::unknownMappingPath($source->displayName(), $rootSource);
        }

        return array_values(array_unique([
            ...$candidate->associations,
            ...$this->defaultSpecificationAssociations($component, $propertyKey, $source, $rootSource),
        ]));
    }

    /**
     * @return list<string>
     */
    private function defaultSpecificationAssociations(string $component, string $propertyKey, MappingSourceReference $source, string $rootSource): array
    {
        if ($source->type !== 'root' || $source->path !== null) {
            return [];
        }

        $defaults = array_values(array_filter(
            $this->bindingRegistry->byType($component),
            static fn (BindingSpecification $specification): bool => $specification->isDefault(),
        ));

        if ($defaults === []) {
            return [];
        }

        if (\count($defaults) > 1) {
            throw ContentSystemException::bindingSpecificationDefaultAmbiguous(
                $component,
                array_map(static fn (BindingSpecification $specification): string => $specification->qualifiedId(), $defaults),
            );
        }

        $entry = $defaults[0]->resolves()[$propertyKey] ?? null;
        $config = $entry === null ? null : RootSourceConfigMap::collapse($entry->config, $rootSource);

        if ($config === null || ($config['entity'] ?? null) !== $source->id) {
            return [];
        }

        $associations = $config['associations'] ?? [];

        if (!\is_array($associations) || !array_is_list($associations)) {
            throw ContentSystemException::invalidFieldValueType('associations', 'list of association paths', get_debug_type($associations));
        }

        $paths = [];
        foreach ($associations as $index => $association) {
            if (!\is_string($association)) {
                throw ContentSystemException::invalidFieldValueType('associations.' . $index, 'string', get_debug_type($association));
            }

            $paths[] = $association;
        }

        return $paths;
    }
}
