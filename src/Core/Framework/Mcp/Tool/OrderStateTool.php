<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @deprecated tag:v6.8.0 - Will be removed, use the MCP tool `shopware-state-transition` ({@see StateTransitionTool}) instead
 */
#[Package('framework')]
#[McpTool(
    name: self::NAME,
    title: 'Order State',
    annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    description: 'Deprecated, use shopware-state-transition instead, which also moves transactions and deliveries and every other entity with a state machine. This tool will be removed. Change the state of an order, its transactions, and/or its deliveries in one call. Looks up the order by orderNumber or orderId. Provide at least one of orderAction, transactionAction, or deliveryAction. The transitions are applied one by one: a record that does not offer the action is skipped, and the call stops at the first transition that fails. Each is reported as applied, skipped, failed, notAttempted or indeterminate, and transitions applied before a failure are kept. After indeterminate, read the order before you retry: the transition may already be applied. Common actions: cancel, process, complete, reopen, paid, refund, ship, retour. Always use dryRun=true (default) to preview available transitions before executing with dryRun=false. See shopware://state-machines resource for all valid states and transitions.'
)]
#[McpToolGroup('order', description: 'Deprecated, use the state toolset: it covers every state machine. Change the status of an order, its payment or its delivery, for example cancel, mark as paid, refund or ship. Reading orders is in the entity toolset.')]
#[McpToolRequires('order:read')]
#[McpToolRequires('order:update', whenArgument: 'orderAction', exceptDryRun: true)]
#[McpToolRequires('order_transaction:update', whenArgument: 'transactionAction', exceptDryRun: true)]
#[McpToolRequires('order_delivery:update', whenArgument: 'deliveryAction', exceptDryRun: true)]
class OrderStateTool extends McpToolResponse
{
    final public const NAME = 'shopware-order-state';

    private const STATUS_APPLIED = 'applied';

    private const STATUS_SKIPPED = 'skipped';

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
        string $orderNumber = '',
        string $orderId = '',
        string $orderAction = '',
        string $transactionAction = '',
        string $deliveryAction = '',
        bool $dryRun = true,
    ): McpToolResult {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', Feature::deprecatedClassMessage(self::class, 'v6.8.0.0', StateTransitionTool::class));

        if ($orderNumber === '' && $orderId === '') {
            return $this->errorResult('Provide either orderNumber or orderId.');
        }

        if ($orderAction === '' && $transactionAction === '' && $deliveryAction === '') {
            return $this->errorResult('Provide at least one of orderAction, transactionAction, or deliveryAction.');
        }

        $context = $this->contextProvider->getContext();

        $order = $this->loadOrder($orderId, $orderNumber, $context);

        if (!$order instanceof OrderEntity) {
            return $this->errorResult('Order not found.', McpToolError::NOT_FOUND);
        }

        $base = [
            'orderId' => $order->getId(),
            'orderNumber' => $order->getOrderNumber(),
        ];

        if ($dryRun) {
            return $this->successResult(array_merge($base, $this->preview($order, $orderAction, $transactionAction, $deliveryAction, $context)), ['dryRun' => true]);
        }

        return $this->apply($order, $base, $orderAction, $transactionAction, $deliveryAction, $context);
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(OrderEntity $order, string $orderAction, string $transactionAction, string $deliveryAction, Context $context): array
    {
        $result = [];
        foreach ($this->plan($order, $orderAction, $transactionAction, $deliveryAction) as [$section, $entityName, $id, $from, $action]) {
            $this->addEntry($result, $section, $this->resolveTransition($entityName, $id, $action, $from, $context, true));
        }

        return $result;
    }

    /**
     * Applies the transitions one by one in the order: order, transactions, deliveries. Each transition is written
     * in its own database transaction by the state machine registry, and there is no transaction around the whole
     * call: a transition dispatches its events (flows, mails, webhooks) right away, and a rollback could not take
     * those back. A record that does not offer the action is skipped, the call stops at the first transition that
     * fails. A transition whose state was written before a later step failed is reported as applied with the error,
     * see {@see self::outcomeAfterFailure()}.
     *
     * @param array{orderId: string, orderNumber: string|null} $base
     */
    private function apply(OrderEntity $order, array $base, string $orderAction, string $transactionAction, string $deliveryAction, Context $context): McpToolResult
    {
        $result = [];
        $failure = null;
        $outcomeAtFailure = self::STATUS_FAILED;
        foreach ($this->plan($order, $orderAction, $transactionAction, $deliveryAction) as [$section, $entityName, $id, $from, $action]) {
            $entry = ['id' => $id, 'from' => $from, 'action' => $action, 'executed' => false];

            if ($failure !== null) {
                $this->addEntry($result, $section, $entry + ['status' => self::STATUS_NOT_ATTEMPTED]);

                continue;
            }

            $targetState = null;

            try {
                $available = $this->getAvailableTransitions($entityName, $id, $context);
                $targetState = $this->targetState($available, $action);
                $entry = $this->stateTransitions->resolve($entityName, $id, $action, $from, $available, $context, false);
            } catch (\Throwable $e) {
                $outcomeAtFailure = $targetState === null ? self::STATUS_FAILED : $this->outcomeAfterFailure($entityName, $id, $targetState, $context);
                $failure = [$entityName, $id, $action, $this->errorMapper->map($e)];
                $this->addEntry($result, $section, match ($outcomeAtFailure) {
                    self::STATUS_APPLIED => ['to' => $targetState, 'executed' => true] + $entry + ['status' => self::STATUS_APPLIED, 'error' => $this->errorOf($failure[3])],
                    self::STATUS_INDETERMINATE => $entry + ['status' => self::STATUS_INDETERMINATE, 'error' => $this->errorOf($failure[3])],
                    default => $entry + ['status' => self::STATUS_FAILED, 'error' => $this->errorOf($failure[3])],
                });

                continue;
            }

            $this->addEntry($result, $section, $entry + ['status' => $entry['executed'] === true ? self::STATUS_APPLIED : self::STATUS_SKIPPED]);
        }

        if ($failure === null) {
            return $this->successResult(array_merge($base, $result), ['dryRun' => false]);
        }

        [$entityName, $id, $action, $error] = $failure;

        return $this->errorResult(
            \sprintf(
                match ($outcomeAtFailure) {
                    self::STATUS_APPLIED => 'Transition "%s" of %s "%s" was applied, but a step after it failed: %s It is kept like the transitions applied before it, the ones after it were not attempted. The status of each transition is in details.',
                    self::STATUS_INDETERMINATE => 'Transition "%s" of %s "%s" failed: %s It could not be checked whether this transition was applied, read the record before you retry it. The transitions applied before it are kept, the ones after it were not attempted. The status of each transition is in details.',
                    default => 'Transition "%s" of %s "%s" failed: %s The transitions applied before it are kept, the ones after it were not attempted. The status of each transition is in details.',
                },
                $action,
                $entityName,
                $id,
                $error->message,
            ),
            $error->code,
            $base + ['failed' => ['entity' => $entityName, 'id' => $id, 'action' => $action]] + $result + $error->details,
        );
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string}> section, entity, id, current state, action
     */
    private function plan(OrderEntity $order, string $orderAction, string $transactionAction, string $deliveryAction): array
    {
        $plan = [];

        if ($orderAction !== '') {
            $plan[] = ['order', OrderDefinition::ENTITY_NAME, $order->getId(), $order->getStateMachineState()?->getTechnicalName() ?? 'unknown', $orderAction];
        }

        if ($transactionAction !== '') {
            foreach ($order->getTransactions() ?? [] as $tx) {
                $plan[] = ['transactions', OrderTransactionDefinition::ENTITY_NAME, $tx->getId(), $tx->getStateMachineState()?->getTechnicalName() ?? 'unknown', $transactionAction];
            }
        }

        if ($deliveryAction !== '') {
            foreach ($order->getDeliveries() ?? [] as $delivery) {
                $plan[] = ['deliveries', OrderDeliveryDefinition::ENTITY_NAME, $delivery->getId(), $delivery->getStateMachineState()?->getTechnicalName() ?? 'unknown', $deliveryAction];
            }
        }

        return $plan;
    }

    /**
     * The order is one entry, transactions and deliveries are lists, as before.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $entry
     */
    private function addEntry(array &$result, string $section, array $entry): void
    {
        if ($section === 'order') {
            $result['order'] = $entry;

            return;
        }

        $result[$section][] = $entry;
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
     * @return self::STATUS_APPLIED|self::STATUS_FAILED|self::STATUS_INDETERMINATE
     */
    private function outcomeAfterFailure(string $entityName, string $id, string $targetState, Context $context): string
    {
        try {
            $criteria = new Criteria([$id]);
            $criteria->addAssociation('stateMachineState');
            $state = $this->registry->getRepository($entityName)->search($criteria, $context)->getEntities()->first()?->get('stateMachineState');
        } catch (\Throwable) {
            return self::STATUS_INDETERMINATE;
        }

        return $state instanceof StateMachineStateEntity && $state->getTechnicalName() === $targetState ? self::STATUS_APPLIED : self::STATUS_FAILED;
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

    private function loadOrder(string $orderId, string $orderNumber, Context $context): ?OrderEntity
    {
        $repository = $this->registry->getRepository(OrderDefinition::ENTITY_NAME);

        $criteria = $orderId !== ''
            ? new Criteria([$orderId])
            : new Criteria();

        if ($orderId === '' && $orderNumber !== '') {
            $criteria->addFilter(new EqualsFilter('orderNumber', $orderNumber));
        }

        $criteria->setLimit(1);
        $criteria->addAssociation('transactions.stateMachineState');
        $criteria->addAssociation('deliveries.stateMachineState');
        $criteria->addAssociation('stateMachineState');

        $result = $repository->search($criteria, $context);
        $order = $result->getEntities()->first();

        return $order instanceof OrderEntity ? $order : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveTransition(
        string $entityName,
        string $entityId,
        string $action,
        string $currentState,
        Context $context,
        bool $dryRun,
    ): array {
        return $this->stateTransitions->resolve(
            $entityName,
            $entityId,
            $action,
            $currentState,
            $this->getAvailableTransitions($entityName, $entityId, $context),
            $context,
            $dryRun,
        );
    }

    /**
     * @return list<array{actionName: string, toStateName: string|null}>
     */
    private function getAvailableTransitions(string $entityName, string $entityId, Context $context): array
    {
        try {
            return $this->stateTransitions->availableTransitions($entityName, $entityId, $context);
        } catch (\Throwable) {
            return [];
        }
    }
}
