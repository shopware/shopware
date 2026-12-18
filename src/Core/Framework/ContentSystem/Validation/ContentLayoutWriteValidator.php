<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Validation;

use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutAdmission;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutWriteContext;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationResolver;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\OutcomeRow;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteOutcome;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * The single ordered content_layout write gate: well-formedness on the decoded tree, then membership of the
 * record's root source in the registry, then resolvability of the tree against that source's root-ambient context,
 * then admissibility of the tree's data mappings against that same source, then resolvability of the root
 * associations the batch adds to the record against that same source.
 * Each layout record gets one verdict, on its state after the whole batch: the tree behind the layout value the
 * batch writes for the record, if it writes one, and the root associations it writes, if it writes them, judged
 * against its resulting root source, the created value or else the stored one.
 * The per-step rationale is inline in validateRecord().
 *
 * The tree is not decoded here: the gate judges the tree the layout field serializer memoized while encoding the
 * column, see {@see LayoutWriteContext}.
 *
 * @internal
 *
 * @final
 */
#[Package('framework')]
class ContentLayoutWriteValidator implements EventSubscriberInterface
{
    public function __construct(
        private readonly LayoutGate $gate,
        private readonly ViolationConstraintMapper $violationMapper,
        private readonly LayoutAdmission $admission,
        private readonly RootSourceRegistry $rootSourceRegistry,
        private readonly WriteOutcome $writeOutcome,
        private readonly StoredMappingValidator $mappingValidator,
        private readonly RootAssociationResolver $rootAssociationResolver,
        private readonly RootAssociationPathRule $rootAssociationPathRule,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [PreWriteValidationEvent::class => 'preValidate'];
    }

    public function preValidate(PreWriteValidationEvent $event): void
    {
        $context = $event->getContext();

        if ($context->hasState(LayoutGate::SKIP_VALIDATION_STATE)) {
            return;
        }

        $extension = $context->getExtension(LayoutWriteContext::EXTENSION_NAME);
        $memo = $extension instanceof LayoutWriteContext ? $extension : null;

        $rows = $this->writeOutcome->resultingRows(
            $event->getCommandsForEntity(ContentLayoutDefinition::ENTITY_NAME),
            [ContentLayoutDefinition::ROOT_SOURCE_FIELD, ContentLayoutDefinition::LAYOUT_FIELD, ContentLayoutDefinition::ROOT_ASSOCIATIONS_FIELD]
        );

        foreach ($rows as $row) {
            $this->validateRecord($event, $row, $context, $memo);
        }
    }

    private function validateRecord(PreWriteValidationEvent $event, OutcomeRow $row, Context $context, ?LayoutWriteContext $memo): void
    {
        $tree = $this->writtenTree($memo, $event->getWriteContext(), $row);
        $setsRootSource = $row->payloadContainsAny(ContentLayoutDefinition::ROOT_SOURCE_FIELD);
        $rootSource = $row->getResultingValue(ContentLayoutDefinition::ROOT_SOURCE_FIELD);
        $violations = new ConstraintViolationList();

        // Step 1: well-formedness on the decoded tree (only when the batch writes the layout column).
        if ($tree !== null) {
            $violations->addAll($this->admission->wellFormednessViolations($tree->roots));
        }

        // Step 2: membership of the resulting root source, so resolve() is never handed an unregistered id. On a
        // layout-only edit it is the stored source: one removed from the registry after the layout was written
        // surfaces as the unknownRootSource 400 instead of the resolve() 500.
        if (($setsRootSource || \is_string($rootSource)) && !$this->isRegistered($rootSource)) {
            $violations->add($this->unknownRootSourceViolation($rootSource));
            $this->collect($event, $row, $violations);

            return;
        }

        // Step 3: resolvability against that root source. A record without one (a stored row that reads null) is
        // left to the DAL's own checks.
        //
        // resolvability() re-runs the analysis; its intrinsic checks are root-context-independent, so it recomputes
        // step 1's intrinsic errors identically and we discard them, keeping only bindingErrors(). The redundant
        // intrinsic pass is deliberate, not a correctness guard: the three steps gate on independent conditions, and
        // step 1 must run on its own for the records that never reach here (the unknown-source early-return, or an
        // edit whose stored source reads null), so folding intrinsic out of step 1 to reuse this report would
        // entangle the three steps to spare one analyze() pass on a bounded admin write.
        if ($tree !== null && \is_string($rootSource)) {
            $report = $this->gate->resolvability(
                new StoredTree($tree->roots, $rootSource, $this->resultingRootAssociations($row)),
                $this->rootSourceRegistry->resolve($rootSource, $context),
            );
            $violations->addAll($this->violationMapper->toConstraintViolationList($report->bindingErrors()));

            // Step 4: admissibility of every stored data mapping against that same root source. It runs here
            // rather than as generic mapping diagnostics so each rule retains its specific error code.
            $violations->addAll($this->mappingValidator->validate($tree->roots, $rootSource));
        }

        // Step 5: resolvability of the root associations the write adds against that same root source, also
        // without a tree and without a root source, against which no path resolves.
        $violations->addAll($this->unresolvableAddedRootAssociations($row, \is_string($rootSource) ? $rootSource : null));

        $this->collect($event, $row, $violations);
    }

    /**
     * A violation on `/rootAssociations/{index}` for each path the written list holds that the stored list does not
     * and that does not resolve. A stored path is never judged, so a write that keeps a path that no longer resolves
     * passes; on create the stored list is empty, so every path is judged.
     */
    private function unresolvableAddedRootAssociations(OutcomeRow $row, ?string $rootSource): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();

        if (!$row->payloadContainsAny(ContentLayoutDefinition::ROOT_ASSOCIATIONS_FIELD)) {
            return $violations;
        }

        $written = $this->decodeRootAssociations($row->getPayloadValue(ContentLayoutDefinition::ROOT_ASSOCIATIONS_FIELD));
        $stored = $row->getStoredValue(ContentLayoutDefinition::ROOT_ASSOCIATIONS_FIELD);
        $added = array_values(array_diff($written, $stored === null ? [] : $this->decodeRootAssociations($stored)));
        $unresolvable = $this->rootAssociationResolver->unresolvable($rootSource, $added);

        foreach ($written as $index => $path) {
            if (\in_array($path, $unresolvable, true)) {
                $violations->add(ContentSystemException::rootAssociationUnresolvableViolation($path, $rootSource, '/rootAssociations/' . $index));
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function resultingRootAssociations(OutcomeRow $row): array
    {
        return $this->decodeRootAssociations($row->getResultingValue(ContentLayoutDefinition::ROOT_ASSOCIATIONS_FIELD));
    }

    /**
     * Decodes a `root_associations` column value; the field serializer wrote it from a validated list.
     *
     * @return list<string>
     */
    private function decodeRootAssociations(mixed $json): array
    {
        if (!\is_string($json)) {
            throw ContentSystemException::invalidFieldValueType(ContentLayoutDefinition::ROOT_ASSOCIATIONS_FIELD, 'string', get_debug_type($json));
        }

        if (str_starts_with(ltrim($json), '{')) {
            throw ContentSystemException::invalidFieldValueType(ContentLayoutDefinition::ROOT_ASSOCIATIONS_FIELD, 'list of association paths', 'object');
        }

        $paths = Json::decodeToList($json, allowEmpty: false);

        if (!$this->rootAssociationPathRule->isValidList($paths)) {
            throw ContentSystemException::invalidFieldValueType(ContentLayoutDefinition::ROOT_ASSOCIATIONS_FIELD, 'list of association paths', get_debug_type($paths));
        }

        return $paths;
    }

    /**
     * The tree behind the layout value the batch writes for the record, looked up in the memo by that value; null
     * when the batch does not write the column. An absent entry throws
     * {@see ContentSystemException::layoutWriteMemoMissing()}.
     */
    private function writtenTree(?LayoutWriteContext $memo, WriteContext $write, OutcomeRow $row): ?StoredTree
    {
        $encoded = $row->getPayloadValue(ContentLayoutDefinition::LAYOUT_FIELD);

        if (!\is_string($encoded)) {
            return null;
        }

        return $memo?->treeFor($write, $encoded)
            ?? throw ContentSystemException::layoutWriteMemoMissing(ContentLayoutDefinition::ENTITY_NAME, $row->path);
    }

    private function isRegistered(mixed $rootSource): bool
    {
        return \is_string($rootSource) && \in_array($rootSource, $this->rootSourceRegistry->knownRootSources(), true);
    }

    private function unknownRootSourceViolation(mixed $rootSource): ConstraintViolation
    {
        $exception = ContentSystemException::unknownRootSource(\is_string($rootSource) ? $rootSource : \get_debug_type($rootSource));

        return new ConstraintViolation(
            $exception->getMessage(),
            $exception->getMessage(),
            [],
            null,
            '/rootSource',
            $rootSource,
            null,
            $exception->getErrorCode(),
        );
    }

    private function collect(PreWriteValidationEvent $event, OutcomeRow $row, ConstraintViolationList $violations): void
    {
        if ($violations->count() === 0) {
            return;
        }

        $event->getExceptions()->add(new WriteConstraintViolationException($violations, $row->path));
    }
}
