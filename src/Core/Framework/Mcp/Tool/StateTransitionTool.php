<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StateMachineStateField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
use Shopware\Core\Framework\Mcp\Suggestion\McpNameSuggester;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @phpstan-type TransitionItem array{entity: string, id: string, action: string, stateField: string}
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-state-transition',
    title: 'State Transition',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    description: 'Move records through their state machine in one call, for example set an order to paid, cancelled or shipped, complete an order, mark a transaction as paid, refund or capture a payment, ship a delivery, or move a return, a quote or a subscription on. Works for every entity that has a state machine, and a call can move several records, even of different entities. Before anything is written, the first transition of each record is checked, and the call changes nothing if one is not available. A later transition of the same record depends on the earlier ones and is only checked when it is applied. The transitions are applied one by one: the call stops at the first failure and reports each as applied, failed, notAttempted or indeterminate. Transitions applied before a failure are kept. After indeterminate, read the record before you retry: the transition may already be applied. Always use dryRun=true (default) first: it changes nothing and returns the current state and the available transitions of each record. See the shopware://state-machines resource for all valid states and transitions.'
)]
#[McpToolGroup('state', description: 'Move orders, payments, deliveries and every other record with a state machine to another state, for example cancel an order, mark it as paid, refund a payment or ship a delivery. Reading the records is in the entity toolset.')]
#[McpToolRequires(operations: ['read'], recordsArgument: 'transitions', entityKey: 'entity')]
#[McpToolRequires(operations: ['update'], recordsArgument: 'transitions', entityKey: 'entity', exceptDryRun: true)]
class StateTransitionTool extends McpToolResponse
{
    /**
     * Every transition costs two reads and a write, so one call must not run thousands of queries.
     */
    public const MAX_TRANSITIONS = 100;

    private const ITEM_KEYS = ['entity', 'id', 'action', 'stateField'];

    private const STATUS_APPLIED = 'applied';

    private const STATUS_FAILED = 'failed';

    /**
     * The transition threw and a second read could not tell whether its state was written.
     */
    private const STATUS_INDETERMINATE = 'indeterminate';

    private const STATUS_NOT_ATTEMPTED = 'notAttempted';

    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpContextProvider $contextProvider,
        private readonly McpStateTransitionService $stateTransitions,
        private readonly McpToolErrorMapper $errorMapper,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'The transitions as a JSON string: one OBJECT, or an ARRAY of objects that are applied one by one in the given order, at most ' . self::MAX_TRANSITIONS . ' per call. Each object has "entity" (e.g. "order", "order_transaction", "order_delivery"), "id" (the record id), "action" (the transition, e.g. "cancel", "paid", "refund", "ship") and, only when the entity has more than one state field, "stateField" (the property name of the field). Example: [{"entity":"order_transaction","id":"...","action":"paid"},{"entity":"order","id":"...","action":"process"}]')]
        string $transitions,
        #[Schema(description: 'Preview without changing anything. Leave true first, then call again with false to apply.')]
        bool $dryRun = true,
    ): McpToolResult {
        $items = $this->parseItems($transitions);
        if ($items instanceof McpToolResult) {
            return $items;
        }

        $context = $this->contextProvider->getContext();

        $previews = $this->preview($items, $context);
        if ($previews instanceof McpToolResult) {
            return $previews;
        }

        if ($dryRun) {
            return $this->successResult(['transitions' => $previews], ['dryRun' => true]);
        }

        $unavailable = $this->firstUnavailable($items, $previews);
        if ($unavailable instanceof McpToolResult) {
            return $unavailable;
        }

        return $this->apply($items, $context);
    }

    /**
     * @return list<TransitionItem>|McpToolResult
     */
    private function parseItems(string $json): array|McpToolResult
    {
        $decoded = $this->decodeJsonOrErrorResult($json, 'transitions');
        if ($decoded instanceof McpToolResult) {
            return $decoded;
        }

        if (!\array_is_list($decoded)) {
            $decoded = [$decoded];
        }

        if ($decoded === []) {
            return $this->errorResult('Provide at least one transition.', McpToolError::INVALID_ARGUMENTS);
        }

        if (\count($decoded) > self::MAX_TRANSITIONS) {
            return $this->errorResult(
                \sprintf('Got %d transitions, a call takes at most %d. Split them into several calls, nothing was changed.', \count($decoded), self::MAX_TRANSITIONS),
                McpToolError::INVALID_ARGUMENTS,
            );
        }

        $items = [];
        $errors = [];
        foreach ($decoded as $index => $raw) {
            $item = $this->parseItem($raw);

            if (\is_string($item)) {
                $errors[] = \sprintf('transitions[%d]: %s', $index, $item);

                continue;
            }

            $items[] = $item;
        }

        if ($errors !== []) {
            return $this->errorResult('Invalid transitions, nothing was changed. ' . implode(' ', $errors), McpToolError::INVALID_ARGUMENTS, ['errors' => $errors]);
        }

        return $items;
    }

    /**
     * @return TransitionItem|string the item, or what is wrong with it
     */
    private function parseItem(mixed $raw): array|string
    {
        if (!\is_array($raw)) {
            return 'Expected an object with "entity", "id" and "action".';
        }

        foreach (array_keys($raw) as $key) {
            if (!\in_array($key, self::ITEM_KEYS, true)) {
                $suggestion = McpNameSuggester::suggest((string) $key, self::ITEM_KEYS);

                return \sprintf('Unknown field "%s", a transition has %s.', $key, implode(', ', array_map(static fn (string $name): string => '"' . $name . '"', self::ITEM_KEYS)))
                    . ($suggestion === null ? '' : \sprintf(' Did you mean "%s"?', $suggestion));
            }
        }

        $entity = $raw['entity'] ?? null;
        $id = $raw['id'] ?? null;
        $action = $raw['action'] ?? null;
        $stateField = $raw['stateField'] ?? '';

        if (!\is_string($entity) || $entity === '' || !\is_string($id) || $id === '' || !\is_string($action) || $action === '' || !\is_string($stateField)) {
            return '"entity", "id" and "action" are required strings, "stateField" is an optional string.';
        }

        if (!Uuid::isValid($id)) {
            return \sprintf('"id" "%s" is not a valid id.', $id);
        }

        if (!$this->registry->has($entity)) {
            return McpUnknownEntity::message($entity, McpUnknownEntity::suggest($this->registry, $entity));
        }

        $stateFields = [];
        foreach ($this->registry->getByEntityName($entity)->getFields() as $field) {
            if ($field instanceof StateMachineStateField) {
                $stateFields[] = $field->getPropertyName();
            }
        }

        if ($stateFields === []) {
            return \sprintf('Entity "%s" has no state machine. The shopware://state-machines resource lists the state machines.', $entity);
        }

        if ($stateField === '') {
            if (\count($stateFields) > 1) {
                return \sprintf('Entity "%s" has several state fields (%s), set "stateField".', $entity, implode(', ', $stateFields));
            }

            $stateField = $stateFields[0];
        } elseif (!\in_array($stateField, $stateFields, true)) {
            return \sprintf('Entity "%s" has no state field "%s", its state fields are: %s.', $entity, $stateField, implode(', ', $stateFields));
        }

        return ['entity' => $entity, 'id' => $id, 'action' => $action, 'stateField' => $stateField];
    }

    /**
     * Reads the current state and the available transitions of every record and changes nothing.
     *
     * @param list<TransitionItem> $items
     *
     * @return list<array<string, mixed>>|McpToolResult
     */
    private function preview(array $items, Context $context): array|McpToolResult
    {
        $previews = [];
        $seen = [];
        foreach ($items as $index => $item) {
            $key = $item['entity'] . '/' . $item['id'] . '/' . $item['stateField'];

            if (isset($seen[$key])) {
                // The record is only read once: a later action depends on the state the earlier ones leave behind.
                $previews[] = [
                    'index' => $index,
                    'entity' => $item['entity'],
                    'stateField' => $item['stateField'],
                    'id' => $item['id'],
                    'action' => $item['action'],
                    'actionValid' => null,
                    'note' => 'Depends on the earlier transitions of this record, so it is checked when applying.',
                ];

                continue;
            }

            $seen[$key] = true;
            $preview = $this->previewItem($index, $item, $context);

            if ($preview instanceof McpToolResult) {
                return $preview;
            }

            $previews[] = $preview;
        }

        return $previews;
    }

    /**
     * @param TransitionItem $item
     *
     * @return array<string, mixed>|McpToolResult
     */
    private function previewItem(int $index, array $item, Context $context): array|McpToolResult
    {
        $from = $this->currentState($item, $context);
        if ($from === null) {
            return $this->errorResult(
                \sprintf('transitions[%d]: %s "%s" not found, nothing was changed.', $index, $item['entity'], $item['id']),
                McpToolError::NOT_FOUND,
                $this->details($index, $item),
            );
        }

        try {
            $available = $this->stateTransitions->availableTransitions($item['entity'], $item['id'], $context, $item['stateField']);
        } catch (ShopwareHttpException $e) {
            $error = $this->errorMapper->map($e);

            return $this->errorResult(\sprintf('transitions[%d]: %s', $index, $error->message), $error->code, $this->details($index, $item) + $error->details);
        }

        return ['index' => $index, 'entity' => $item['entity'], 'stateField' => $item['stateField']]
            + $this->stateTransitions->resolve($item['entity'], $item['id'], $item['action'], $from, $available, $context, true, $item['stateField']);
    }

    /**
     * Fails before anything is written when a record cannot take its first action, with the check of every
     * transition in `details.transitions`. A later action on the same record depends on the state its earlier
     * actions leave behind, so it is checked while applying.
     *
     * @param list<TransitionItem> $items
     * @param list<array<string, mixed>> $previews
     */
    private function firstUnavailable(array $items, array $previews): ?McpToolResult
    {
        $seen = [];
        foreach ($items as $index => $item) {
            $key = $item['entity'] . '/' . $item['id'] . '/' . $item['stateField'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if ($previews[$index]['actionValid'] !== true) {
                return $this->unavailableResult($index, $item, (string) $previews[$index]['from'], $previews[$index]['availableTransitions'], $previews);
            }
        }

        return null;
    }

    /**
     * Applies the transitions one by one, each in its own database transaction, and stops at the first one
     * that fails. There is no transaction around the whole batch: a transition dispatches its events (flows,
     * mails, webhooks) right away, and a rollback could not take those back. A transition whose state was written
     * before a later step failed is reported as applied with the error, see {@see self::outcomeAfterFailure()}.
     *
     * @param list<TransitionItem> $items
     */
    private function apply(array $items, Context $context): McpToolResult
    {
        $statuses = [];
        $failure = null;
        $outcomeAtFailure = self::STATUS_FAILED;
        foreach ($items as $index => $item) {
            $status = ['index' => $index, 'entity' => $item['entity'], 'stateField' => $item['stateField'], 'id' => $item['id'], 'action' => $item['action']];

            if ($failure !== null) {
                $statuses[] = $status + ['status' => self::STATUS_NOT_ATTEMPTED];

                continue;
            }

            $from = 'unknown';
            $targetState = null;

            try {
                $from = $this->currentState($item, $context) ?? 'unknown';
                $available = $this->stateTransitions->availableTransitions($item['entity'], $item['id'], $context, $item['stateField']);
                $targetState = $this->targetState($available, $item['action']);
                $result = $this->stateTransitions->resolve($item['entity'], $item['id'], $item['action'], $from, $available, $context, false, $item['stateField']);
            } catch (\Throwable $e) {
                $failure = [$index, $this->errorMapper->map($e)];
                $outcomeAtFailure = $targetState === null ? self::STATUS_FAILED : $this->outcomeAfterFailure($item, $targetState, $context);
                $statuses[] = $status + match ($outcomeAtFailure) {
                    self::STATUS_APPLIED => ['status' => self::STATUS_APPLIED, 'from' => $from, 'to' => $targetState, 'error' => $this->errorOf($failure[1])],
                    self::STATUS_INDETERMINATE => ['status' => self::STATUS_INDETERMINATE, 'from' => $from, 'error' => $this->errorOf($failure[1])],
                    default => ['status' => self::STATUS_FAILED, 'from' => $from, 'error' => $this->errorOf($failure[1])],
                };

                continue;
            }

            if ($result['executed'] !== true) {
                $failure = [$index, new McpToolError(
                    $this->unavailableMessage($item, $from),
                    McpToolError::INVALID_ARGUMENTS,
                    ['currentState' => $from, 'availableTransitions' => $available],
                )];
                $statuses[] = $status + ['status' => self::STATUS_FAILED, 'from' => $from, 'error' => $this->errorOf($failure[1])];

                continue;
            }

            $statuses[] = $status + ['status' => self::STATUS_APPLIED, 'from' => $from, 'to' => $result['to'] ?? null];
        }

        if ($failure === null) {
            return $this->successResult(['transitions' => $statuses], ['dryRun' => false]);
        }

        [$failedIndex, $error] = $failure;

        return $this->errorResult(
            \sprintf(
                match ($outcomeAtFailure) {
                    self::STATUS_APPLIED => 'transitions[%d]: The transition was applied, but a step after it failed: %s Applied and kept: %d. Not attempted: %d. details.transitions has the status of each transition.',
                    self::STATUS_INDETERMINATE => 'transitions[%d]: %s It could not be checked whether this transition was applied, read the record before you retry it. Applied before it and kept: %d. Not attempted: %d. details.transitions has the status of each transition.',
                    default => 'transitions[%d]: %s Applied before it and kept: %d. Not attempted: %d. details.transitions has the status of each transition.',
                },
                $failedIndex,
                $error->message,
                $outcomeAtFailure === self::STATUS_APPLIED ? $failedIndex + 1 : $failedIndex,
                \count($items) - $failedIndex - 1,
            ),
            $error->code,
            $this->details($failedIndex, $items[$failedIndex]) + $error->details + ['transitions' => $statuses],
        );
    }

    /**
     * @param list<array{actionName: string, toStateName: string|null}> $available
     */
    private function targetState(array $available, string $action): ?string
    {
        foreach ($available as $transition) {
            if ($transition['actionName'] === $action) {
                return $transition['toStateName'];
            }
        }

        return null;
    }

    /**
     * `StateMachineRegistry::transition()` commits the new state and its history before it dispatches the
     * transition events, so an exception from an event subscriber (a flow, `CustomerMetaFieldSubscriber`, ...)
     * leaves the transition applied. The transition counts as applied when the record is now in the state the
     * action leads to. Any other state means this call did not write it, for example because a concurrent
     * request changed the record. When the record cannot be read again, the outcome is indeterminate.
     *
     * @param TransitionItem $item
     *
     * @return self::STATUS_APPLIED|self::STATUS_FAILED|self::STATUS_INDETERMINATE
     */
    private function outcomeAfterFailure(array $item, string $targetState, Context $context): string
    {
        try {
            $current = $this->currentState($item, $context);
        } catch (\Throwable) {
            return self::STATUS_INDETERMINATE;
        }

        return $current === $targetState ? self::STATUS_APPLIED : self::STATUS_FAILED;
    }

    /**
     * @return array{code: string, message: string, details?: array<string, mixed>}
     */
    private function errorOf(McpToolError $error): array
    {
        $described = ['code' => $error->code, 'message' => $error->message];

        if ($error->details !== []) {
            $described['details'] = $error->details;
        }

        return $described;
    }

    /**
     * @param TransitionItem $item
     */
    private function unavailableMessage(array $item, string $from): string
    {
        return \sprintf('Transition "%s" is not available for %s "%s" in state "%s".', $item['action'], $item['entity'], $item['id'], $from);
    }

    /**
     * @param TransitionItem $item
     * @param list<array{actionName: string, toStateName: string|null}> $available
     * @param list<array<string, mixed>> $previews
     */
    private function unavailableResult(int $index, array $item, string $from, array $available, array $previews): McpToolResult
    {
        return $this->errorResult(
            \sprintf('transitions[%d]: %s Nothing was changed.', $index, $this->unavailableMessage($item, $from)),
            McpToolError::INVALID_ARGUMENTS,
            $this->details($index, $item) + ['currentState' => $from, 'availableTransitions' => $available, 'transitions' => $previews],
        );
    }

    /**
     * @param TransitionItem $item
     *
     * @return array<string, mixed>
     */
    private function details(int $index, array $item): array
    {
        return ['index' => $index, 'entity' => $item['entity'], 'id' => $item['id'], 'action' => $item['action']];
    }

    /**
     * @param TransitionItem $item
     *
     * @return string|null the technical name of the current state, null if the record does not exist
     */
    private function currentState(array $item, Context $context): ?string
    {
        $record = $this->registry->getRepository($item['entity'])->search(new Criteria([$item['id']]), $context)->getEntities()->first();

        if ($record === null) {
            return null;
        }

        $stateId = $record->get($item['stateField']);
        if (!\is_string($stateId)) {
            return 'unknown';
        }

        $state = $this->registry->getRepository('state_machine_state')->search(new Criteria([$stateId]), $context)->getEntities()->first();

        return $state instanceof StateMachineStateEntity ? $state->getTechnicalName() : 'unknown';
    }
}
