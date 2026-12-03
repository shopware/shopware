<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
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
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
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
    description: 'Move records through their state machine in one call, for example set an order to paid, cancelled or shipped, complete an order, mark a transaction as paid, refund or capture a payment, ship a delivery, or move a return, a quote or a subscription on. Works for every entity that has a state machine, and a call can move several records, even of different entities. All transitions run in one database transaction: if one fails, none is applied. Always use dryRun=true (default) first: it changes nothing and returns the current state and the available transitions of each record. See the shopware://state-machines resource for all valid states and transitions.'
)]
#[McpToolGroup('state', description: 'Move orders, payments, deliveries and every other record with a state machine to another state, for example cancel an order, mark it as paid, refund a payment or ship a delivery. Reading the records is in the entity toolset.')]
#[McpToolRequires(operations: ['read'], recordsArgument: 'transitions', entityKey: 'entity')]
#[McpToolRequires(operations: ['update'], recordsArgument: 'transitions', entityKey: 'entity', exceptDryRun: true)]
class StateTransitionTool extends McpToolResponse
{
    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpContextProvider $contextProvider,
        private readonly McpStateTransitionService $stateTransitions,
        private readonly Connection $connection,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'The transitions as a JSON string: one OBJECT, or an ARRAY of objects that are applied in the given order. Each object has "entity" (e.g. "order", "order_transaction", "order_delivery"), "id" (the record id), "action" (the transition, e.g. "cancel", "paid", "refund", "ship") and, only when the entity has more than one state field, "stateField" (the property name of the field). Example: [{"entity":"order_transaction","id":"...","action":"paid"},{"entity":"order","id":"...","action":"process"}]')]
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
            return \sprintf('Entity "%s" not found. Use the shopware://entities resource for available entity names.', $entity);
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
            return $this->errorResult(\sprintf('transitions[%d]: %s', $index, $e->getMessage()), McpToolError::TOOL_ERROR, $this->details($index, $item));
        }

        return ['index' => $index, 'entity' => $item['entity'], 'stateField' => $item['stateField']]
            + $this->stateTransitions->resolve($item['entity'], $item['id'], $item['action'], $from, $available, $context, true, $item['stateField']);
    }

    /**
     * Fails before anything is written when a record cannot take its first action. A later action on the
     * same record depends on the state its earlier actions leave behind, so it is checked while applying.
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
                return $this->unavailableResult($index, $item, (string) $previews[$index]['from'], $previews[$index]['availableTransitions'], false);
            }
        }

        return null;
    }

    /**
     * @param list<TransitionItem> $items
     */
    private function apply(array $items, Context $context): McpToolResult
    {
        // Nested DAL transactions run on savepoints. The transition events are dispatched while the
        // transaction is open, and what they queued outside the database (cache invalidations, messages, mails)
        // is not undone by the rollback.
        $this->connection->beginTransaction();

        try {
            $applied = [];
            foreach ($items as $index => $item) {
                $from = $this->currentState($item, $context) ?? 'unknown';
                $available = $this->stateTransitions->availableTransitions($item['entity'], $item['id'], $context, $item['stateField']);
                $result = $this->stateTransitions->resolve($item['entity'], $item['id'], $item['action'], $from, $available, $context, false, $item['stateField']);

                if ($result['executed'] !== true) {
                    $this->connection->rollBack();

                    return $this->unavailableResult($index, $item, $from, $available, true);
                }

                $applied[] = ['index' => $index, 'entity' => $item['entity'], 'stateField' => $item['stateField']] + $result;
            }

            $this->connection->commit();
        } catch (ShopwareHttpException $e) {
            $this->connection->rollBack();

            return $this->errorResult(
                \sprintf('transitions[%d]: %s All transitions were rolled back.', \count($applied), $e->getMessage()),
                McpToolError::TOOL_ERROR,
                $this->details(\count($applied), $items[\count($applied)]) + ['rolledBack' => true],
            );
        } catch (\Throwable $e) {
            $this->connection->rollBack();

            throw $e;
        }

        return $this->successResult(['transitions' => $applied], ['dryRun' => false]);
    }

    /**
     * @param TransitionItem $item
     * @param list<array{actionName: string, toStateName: string|null}> $available
     */
    private function unavailableResult(int $index, array $item, string $from, array $available, bool $rolledBack): McpToolResult
    {
        return $this->errorResult(
            \sprintf(
                'transitions[%d]: transition "%s" is not available for %s "%s" in state "%s", %s.',
                $index,
                $item['action'],
                $item['entity'],
                $item['id'],
                $from,
                $rolledBack ? 'all transitions were rolled back' : 'nothing was changed',
            ),
            McpToolError::INVALID_ARGUMENTS,
            $this->details($index, $item) + ['currentState' => $from, 'availableTransitions' => $available, 'rolledBack' => $rolledBack],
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
