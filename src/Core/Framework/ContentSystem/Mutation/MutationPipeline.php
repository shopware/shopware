<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationResolver;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Mapping\DefaultMappingSeeder;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingAssociationResolver;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @final
 */
#[Package('framework')]
class MutationPipeline
{
    public function __construct(
        private readonly LayoutDiagnostics $diagnostics,
        private readonly ContextConsumerMirror $contextMirror,
        private readonly DefaultMappingSeeder $defaultMappingSeeder,
        private readonly RootAssociationResolver $rootAssociationResolver,
        private readonly MappingAssociationResolver $mappingAssociationResolver,
    ) {
    }

    /**
     * @param StoredTree $tree the decoded draft tree
     * @param list<ProvidedContext>|null $rootContext the bound source's root-ambient context, or null when none is bound
     */
    public function run(LayoutMutation $mutation, StoredTree $tree, ?array $rootContext): MutationResult
    {
        $applied = $mutation->apply($tree);
        $scaffoldedIds = $mutation->freshlyScaffolded();
        $seeded = $this->defaultMappingSeeder->seed($applied, $scaffoldedIds);
        $mutated = $this->withRootAssociations(
            $seeded,
            $tree->rootAssociations,
            $mutation,
            [...$mutation->introducedMappings(), ...$this->seededMappings($applied, $seeded, $scaffoldedIds)],
        );

        $analysis = $this->diagnostics->analyze($mutated, $rootContext);

        $wired = $this->contextMirror->apply($mutated, $analysis->resolutions, $scaffoldedIds);

        // Re-analyze only when the wiring changed the tree, so the returned diagnostics and resolutions describe the returned tree.
        if ($wired !== $mutated) {
            $analysis = $this->diagnostics->analyze($wired, $rootContext);
        }

        return MutationResult::fromAnalyzedMutation($wired, $analysis, $mutation);
    }

    /**
     * The layout's list after the op: the input list without the paths the op removes, then each path the op
     * requests and each association an introduced mapping needs, appended once in that order. Every path the input
     * list does not hold is resolved against the root source and refused when it does not resolve; a path the input
     * list holds is never judged.
     *
     * @param list<string> $input
     * @param list<IntroducedMapping> $introduced
     */
    private function withRootAssociations(StoredTree $tree, array $input, LayoutMutation $mutation, array $introduced): StoredTree
    {
        $list = array_values(array_diff($input, $mutation->removedRootAssociations()));

        foreach ([...$mutation->requestedRootAssociations(), ...$this->mappingAssociations($tree->rootSource, $introduced)] as $path) {
            if (!\in_array($path, $list, true)) {
                $list[] = $path;
            }
        }

        $unresolvable = $this->rootAssociationResolver->unresolvable($tree->rootSource, array_values(array_diff($list, $input)));

        if ($unresolvable !== []) {
            throw ContentSystemException::rootAssociationUnresolvable($unresolvable[0], $tree->rootSource);
        }

        return $list === $tree->rootAssociations ? $tree : $tree->withRootAssociations($list);
    }

    /**
     * @param list<IntroducedMapping> $introduced
     *
     * @return list<string>
     */
    private function mappingAssociations(?string $rootSource, array $introduced): array
    {
        $paths = [];

        foreach ($introduced as $mapping) {
            // map-property and the default seeding both refuse to map without a root source, so none is introduced then
            $source = $rootSource ?? throw ContentSystemException::mappingRootSourceMissing($mapping->elementId, $mapping->propertyKey);

            foreach ($this->mappingAssociationResolver->forWholeFieldMapping($mapping->component, $mapping->propertyKey, $mapping->source, $source) as $path) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * The mappings the default seeding added: a consumer on a freshly scaffolded element that the applied tree did
     * not hold. A mapping the op carried onto the element was there before seeding, so it is not one of them.
     *
     * @param list<string> $scaffoldedIds
     *
     * @return list<IntroducedMapping>
     */
    private function seededMappings(StoredTree $applied, StoredTree $seeded, array $scaffoldedIds): array
    {
        $mappings = [];

        foreach ($scaffoldedIds as $elementId) {
            $element = $seeded->find($elementId) ?? throw ContentSystemException::mutationTargetNotFound($elementId);
            $before = ($applied->find($elementId) ?? throw ContentSystemException::mutationTargetNotFound($elementId))->contextDefinitions->getAllConsumers();

            foreach ($element->contextDefinitions->getAllConsumers() as $propertyKey => $consumer) {
                if ($consumer->source === null || isset($before[$propertyKey])) {
                    continue;
                }

                $mappings[] = new IntroducedMapping($elementId, $element->component, (string) $propertyKey, $consumer->source);
            }
        }

        return $mappings;
    }
}
