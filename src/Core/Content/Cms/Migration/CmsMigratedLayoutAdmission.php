<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Diagnostics\ViolationSeverity;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElements;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * Attaches the migrated nodes the way a preset is provisioned, so type defaults, default bindings and default
 * mappings apply, and swaps every element the write gate would reject for a placeholder until the layout is
 * resolvable.
 *
 * @internal
 *
 * @phpstan-import-type Node from CmsMigrationNodeFactory
 */
#[Package('discovery')]
class CmsMigratedLayoutAdmission
{
    private const MAX_PASSES = 10;

    public function __construct(
        private readonly DraftLayoutDecoder $decoder,
        private readonly MutationPipeline $pipeline,
        private readonly AbstractContentSystemElementTypeRegistry $types,
        private readonly AbstractContentSystemBindingSpecificationRegistry $bindingRegistry,
        private readonly BindingApplicator $bindingApplicator,
        private readonly RootSourceRegistry $rootSourceRegistry,
        private readonly CmsMigrationNodeFactory $nodes,
    ) {
    }

    /**
     * @param list<Node> $payload
     *
     * @return array{0: list<Node>, 1: MutationResult} the admitted payload and its scaffolded result
     */
    public function admit(array $payload, string $rootSource, Context $context, CmsMigrationNotes $notes): array
    {
        $rootContext = $this->rootSourceRegistry->resolveGated($rootSource, $context);

        for ($pass = 0; $pass < self::MAX_PASSES; ++$pass) {
            $mutation = new AttachElements($this->types, $this->decoder->decode($payload), $this->bindingRegistry, $this->bindingApplicator, isNewScaffold: true);
            $result = $this->pipeline->run($mutation, new StoredTree([], $rootSource), $rootContext);

            // Attaching mints new element ids but keeps the structure, so a stored id is traced back by position.
            $payloadIds = $this->payloadIds($result->layout->roots, $payload);
            $errors = [];
            foreach ($result->diagnostics->violations as $violation) {
                if ($violation->severity() === ViolationSeverity::Error) {
                    $errors[$payloadIds[$violation->elementId] ?? $violation->elementId][] = $violation->message;
                }
            }

            if ($errors === []) {
                return [$payload, $result];
            }

            foreach ($errors as $elementId => $messages) {
                $replaced = false;
                $payload = $this->replaceNode($payload, (string) $elementId, implode(' ', $messages), $notes, $replaced);
                if (!$replaced) {
                    throw CmsException::migrationUnresolvable(implode(' ', $messages));
                }
            }
        }

        throw CmsException::migrationUnresolvable('the layout is still not resolvable after replacing its invalid elements');
    }

    /**
     * @param list<StoredElement> $elements
     * @param list<Node> $nodes
     *
     * @return array<string, string> payload ids keyed by stored element id
     */
    private function payloadIds(array $elements, array $nodes): array
    {
        $ids = [];
        foreach (array_values($elements) as $index => $element) {
            $node = $nodes[$index] ?? null;
            if ($node === null) {
                continue;
            }

            $ids[$element->id] = $node['id'];
            foreach ($element->slots as $slot => $children) {
                $ids += $this->payloadIds($children, $node['slots'][$slot] ?? []);
            }
        }

        return $ids;
    }

    /**
     * @param list<Node> $nodes
     *
     * @return list<Node>
     */
    private function replaceNode(array $nodes, string $elementId, string $reason, CmsMigrationNotes $notes, bool &$replaced): array
    {
        foreach ($nodes as $index => $node) {
            if ($node['id'] === $elementId) {
                $notes->add(\sprintf('"%s" was replaced by a placeholder because the content system rejects it: %s', $node['component'], $reason));
                $nodes[$index] = [...$this->nodes->placeholder($node['component']), 'id' => $elementId];
                $replaced = true;

                return $nodes;
            }

            foreach ($node['slots'] ?? [] as $slot => $children) {
                $nodes[$index]['slots'][$slot] = $this->replaceNode($children, $elementId, $reason, $notes, $replaced);
                if ($replaced) {
                    return $nodes;
                }
            }
        }

        return $nodes;
    }
}
