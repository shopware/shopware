<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation\Op;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerBaseKeyResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextConsumer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextDefinitions;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Mutation\AbstractLayoutMutation;
use Shopware\Core\Framework\Log\Package;

/**
 * Maps one declared property to a catalogued path, root-scoped on the layout's root source or item-scoped on the
 * item source of the repeated slot enclosing the element. The caller names the scope; it is never inferred from
 * the source.
 *
 * @internal
 */
#[Package('framework')]
final class MapProperty extends AbstractLayoutMutation
{
    public function __construct(
        private readonly AbstractContentSystemElementTypeRegistry $typeRegistry,
        private readonly StoredMappingInspector $mappingInspector,
        private readonly string $elementId,
        private readonly string $propertyKey,
        private readonly MappingSourceReference $source,
        private readonly ConsumerScope $scope = ConsumerScope::Root,
    ) {
    }

    public function apply(StoredTree $tree): StoredTree
    {
        $rootSource = match ($this->scope) {
            ConsumerScope::Root => $this->requireRootSource($tree),
            ConsumerScope::Item => null,
            ConsumerScope::Parent => throw ContentSystemException::invalidFieldValueType('scope', 'root|item', $this->scope->value),
        };
        $node = $tree->find($this->elementId);

        if ($node === null) {
            throw ContentSystemException::mutationTargetNotFound($this->elementId);
        }

        $this->requireRegistered($this->typeRegistry, $node->component);
        $candidate = $rootSource === null
            ? $this->mappingInspector->admitItemProperty($tree->roots, $node, $this->propertyKey, $this->source)
            : $this->mappingInspector->admitProperty($node->component, $this->propertyKey, $this->source, $rootSource);
        if ($candidate instanceof ContentSystemException) {
            throw $candidate;
        }

        $definitions = $node->contextDefinitions;
        $consumers = $definitions->getAllConsumers();
        $baseKeyResolver = new ConsumerBaseKeyResolver();
        $mappingConsumers = new MappingConsumers();
        $targetBaseKey = $baseKeyResolver->resolve($this->propertyKey);

        foreach ($consumers as $contextKey => $consumer) {
            $contextKey = (string) $contextKey;
            $baseKey = $baseKeyResolver->resolve($consumer->propertyAlias ?? $contextKey);
            if ($contextKey !== $this->propertyKey && $baseKey !== $targetBaseKey) {
                continue;
            }

            if ($contextKey !== $this->propertyKey || !$mappingConsumers->isMapping($consumer)) {
                throw ContentSystemException::propertyAliasCollision($targetBaseKey, $contextKey, $this->propertyKey);
            }
        }

        $consumers[$this->propertyKey] = new ContextConsumer(
            type: $candidate->contextType,
            required: false,
            scope: $this->scope,
            source: $candidate->source,
        );

        $replacement = $node->withContextDefinitions(new ContextDefinitions(
            $definitions->getAllProviders(),
            $consumers,
        ));
        $this->affected = [$replacement->id];

        return $tree->replace($this->elementId, $replacement);
    }

    private function requireRootSource(StoredTree $tree): string
    {
        if ($tree->rootSource === null || $tree->rootSource === '') {
            throw ContentSystemException::mappingRootSourceMissing($this->elementId, $this->propertyKey);
        }

        return $tree->rootSource;
    }
}
