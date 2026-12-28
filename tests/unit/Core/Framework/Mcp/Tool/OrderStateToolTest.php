<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Feature\FeatureException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
use Shopware\Core\Framework\Mcp\Tool\OrderStateTool;
use Shopware\Core\Framework\Mcp\Tool\StateTransitionTool;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionEntity;
use Shopware\Core\System\StateMachine\StateMachineException;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OrderStateTool::class)]
class OrderStateToolTest extends TestCase
{
    public function testThrowsWithTheMajorFlag(): void
    {
        $tool = $this->createTool($this->buildOrder('open', 'open', 'open'), availableActions: ['process']);

        $this->expectExceptionObject(FeatureException::error(
            'Tried to access deprecated functionality: ' . Feature::deprecatedClassMessage(OrderStateTool::class, 'v6.8.0.0', StateTransitionTool::class)
        ));

        ($tool)(orderNumber: '10001', orderAction: 'process');
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testDryRunWithCancelAction(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createTool($order, availableActions: ['cancel']);

        $output = ($tool)(orderNumber: '10001', orderAction: 'cancel', transactionAction: 'cancel', deliveryAction: 'cancel', dryRun: true);

        static::assertFalse($output->isError());
        static::assertTrue($output->meta['dryRun']);
        static::assertSame('cancel', $output->data['order']['action']);
        static::assertTrue($output->data['order']['actionValid']);
        static::assertCount(1, $output->data['transactions']);
        static::assertCount(1, $output->data['deliveries']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCommitWithProcessAndShip(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createTool($order, availableActions: ['process', 'ship'], executeTransitions: true);

        $output = ($tool)(orderNumber: '10001', orderAction: 'process', deliveryAction: 'ship', dryRun: false);

        static::assertFalse($output->isError());
        static::assertFalse($output->meta['dryRun']);
        static::assertTrue($output->data['order']['executed']);
        static::assertArrayNotHasKey('transactions', $output->data);
        static::assertTrue($output->data['deliveries'][0]['executed']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testOnlyTransactionAction(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createTool($order, availableActions: ['paid'], executeTransitions: true);

        $output = ($tool)(orderNumber: '10001', transactionAction: 'paid', dryRun: false);

        static::assertFalse($output->isError());
        static::assertArrayNotHasKey('order', $output->data);
        static::assertTrue($output->data['transactions'][0]['executed']);
        static::assertArrayNotHasKey('deliveries', $output->data);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testTransitionNotAvailableReturnsNote(): void
    {
        $order = $this->buildOrder('in_progress', 'open', 'open');
        $tool = $this->createTool($order, availableActions: []);

        $output = ($tool)(orderNumber: '10001', orderAction: 'cancel', dryRun: false);

        static::assertFalse($output->isError());
        static::assertFalse($output->data['order']['executed']);
        static::assertStringContainsString('not available', $output->data['order']['note']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testDryRunShowsAvailableTransitions(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createTool($order, availableActions: ['cancel', 'process']);

        $output = ($tool)(orderNumber: '10001', orderAction: 'cancel', dryRun: true);

        static::assertFalse($output->isError());
        static::assertCount(2, $output->data['order']['availableTransitions']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testOnlyTransactionWritePrivilegeCheckedWhenOnlyTransactionAction(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['order:read', 'order_transaction:update']);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createToolWithContext($order, $context, availableActions: ['paid'], executeTransitions: true);

        $output = ($tool)(orderNumber: '10001', transactionAction: 'paid', dryRun: false);

        static::assertFalse($output->isError());
        static::assertTrue($output->data['transactions'][0]['executed']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testOrderNotFoundReturnsError(): void
    {
        $tool = $this->createTool(null, availableActions: []);

        $output = ($tool)(orderNumber: '99999', orderAction: 'cancel');

        static::assertTrue($output->isError());
        static::assertSame('Order not found.', $output->error->message);
        static::assertSame(McpToolError::NOT_FOUND, $output->error->code);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLookupByOrderId(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createTool($order, availableActions: ['cancel']);

        $output = ($tool)(orderId: $order->getId(), orderAction: 'cancel', dryRun: true);

        static::assertFalse($output->isError());
        static::assertSame('cancel', $output->data['order']['action']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testNoIdentifierReturnsError(): void
    {
        $tool = $this->createTool(null, availableActions: []);

        $output = ($tool)(orderAction: 'cancel');

        static::assertTrue($output->isError());
        static::assertStringContainsString('orderNumber or orderId', $output->error->message);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testNoActionReturnsError(): void
    {
        $tool = $this->createTool(null, availableActions: []);

        $output = ($tool)(orderNumber: '10001');

        static::assertTrue($output->isError());
        static::assertStringContainsString('orderAction, transactionAction, or deliveryAction', $output->error->message);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetAvailableTransitionsExceptionTreatsAsEmpty(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createTool($order, availableActions: [], throwOnGetTransitions: true);

        $output = ($tool)(orderNumber: '10001', orderAction: 'cancel', dryRun: true);

        static::assertFalse($output->isError());
        static::assertFalse($output->data['order']['actionValid']);
        static::assertSame([], $output->data['order']['availableTransitions']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCommitStopsAtTheFirstFailingTransitionAndReportsEachTransition(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $applied = [];
        $tool = $this->createToolWithContext(
            $order,
            Context::createDefaultContext(),
            ['process', 'paid', 'ship'],
            transition: function (Transition $transition) use (&$applied): StateMachineStateCollection {
                if ($transition->getEntityName() === 'order_transaction') {
                    throw StateMachineException::illegalStateTransition('open', 'paid', ['process']);
                }

                $applied[] = $transition->getEntityName();

                return new StateMachineStateCollection();
            },
        );

        $output = ($tool)(orderNumber: '10001', orderAction: 'process', transactionAction: 'paid', deliveryAction: 'ship', dryRun: false);

        static::assertTrue($output->isError());
        static::assertSame(['order'], $applied, 'The delivery after the failed transaction must not be attempted.');
        static::assertStringContainsString('Transition "paid" of order_transaction', $output->error->message);
        static::assertStringContainsString('applied before it are kept', $output->error->message);

        $details = $output->error->details;
        static::assertSame(['entity' => 'order_transaction', 'id' => $order->getTransactions()?->first()?->getId(), 'action' => 'paid'], $details['failed']);
        static::assertSame('applied', $details['order']['status']);
        static::assertTrue($details['order']['executed']);
        static::assertSame('failed', $details['transactions'][0]['status']);
        static::assertFalse($details['transactions'][0]['executed']);
        static::assertArrayHasKey('code', $details['transactions'][0]['error']);
        static::assertSame('notAttempted', $details['deliveries'][0]['status']);
        static::assertFalse($details['deliveries'][0]['executed']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCommitReportsATransitionWhoseEventSubscriberFailsAsApplied(): void
    {
        // StateMachineRegistry::transition() commits the new state before it dispatches the transition events,
        // so a failing subscriber leaves the order in its new state.
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createToolWithContext(
            $order,
            Context::createDefaultContext(),
            ['process', 'ship'],
            transition: static function () use ($order): never {
                $inProgress = new StateMachineStateEntity();
                $inProgress->setId(Uuid::randomHex());
                $inProgress->setTechnicalName('process_target');
                $order->setStateMachineState($inProgress);

                throw new \RuntimeException('subscriber failed');
            },
        );

        $output = ($tool)(orderNumber: '10001', orderAction: 'process', deliveryAction: 'ship', dryRun: false);

        static::assertSame(McpToolError::INTERNAL_ERROR, $output->error?->code);
        static::assertStringContainsString('Transition "process" of order "' . $order->getId() . '" was applied, but a step after it failed:', $output->error->message);

        $details = $output->error->details;
        static::assertSame('applied', $details['order']['status']);
        static::assertTrue($details['order']['executed']);
        static::assertSame('open', $details['order']['from']);
        static::assertSame('process_target', $details['order']['to']);
        static::assertSame(McpToolError::INTERNAL_ERROR, $details['order']['error']['code']);
        static::assertSame('notAttempted', $details['deliveries'][0]['status']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCommitDoesNotReportAConcurrentStateChangeAsApplied(): void
    {
        // The transition fails without writing anything while another request moves the order to a state that
        // is not the target of the action: it is no transition of this call.
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createToolWithContext(
            $order,
            Context::createDefaultContext(),
            ['process'],
            transition: static function () use ($order): never {
                $other = new StateMachineStateEntity();
                $other->setId(Uuid::randomHex());
                $other->setTechnicalName('cancelled');
                $order->setStateMachineState($other);

                throw StateMachineException::illegalStateTransition('open', 'process', []);
            },
        );

        $output = ($tool)(orderNumber: '10001', orderAction: 'process', dryRun: false);

        static::assertTrue($output->isError());
        static::assertStringContainsString('Transition "process" of order', $output->error->message);
        static::assertStringNotContainsString('was applied', $output->error->message);
        static::assertSame('failed', $output->error->details['order']['status']);
        static::assertFalse($output->error->details['order']['executed']);
        static::assertArrayNotHasKey('to', $output->error->details['order']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCommitReportsATransitionAsIndeterminateWhenTheRecordCannotBeReadAgain(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createToolWithContext(
            $order,
            Context::createDefaultContext(),
            ['process', 'ship'],
            transition: static fn (): never => throw new \RuntimeException('subscriber failed'),
            throwOnSecondSearch: true,
        );

        $output = ($tool)(orderNumber: '10001', orderAction: 'process', deliveryAction: 'ship', dryRun: false);

        static::assertTrue($output->isError());
        static::assertStringContainsString('It could not be checked whether this transition was applied', $output->error->message);

        $details = $output->error->details;
        static::assertSame('indeterminate', $details['order']['status']);
        static::assertFalse($details['order']['executed']);
        static::assertArrayNotHasKey('to', $details['order']);
        static::assertSame('notAttempted', $details['deliveries'][0]['status']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCommitSkipsARecordWithoutTheActionAndAppliesTheRest(): void
    {
        $order = $this->buildOrder('open', 'paid', 'open');
        $openTransaction = $this->buildTransaction('open');
        $order->getTransactions()?->add($openTransaction);
        $paidTransactionId = $order->getTransactions()?->first()?->getId();

        $applied = [];
        $tool = $this->createToolWithContext(
            $order,
            Context::createDefaultContext(),
            ['paid'],
            transition: function (Transition $transition) use (&$applied): StateMachineStateCollection {
                $applied[] = $transition->getEntityId();

                return new StateMachineStateCollection();
            },
            availableActionsFor: fn (string $entityId): array => $entityId === $paidTransactionId ? [] : ['paid'],
        );

        $output = ($tool)(orderNumber: '10001', transactionAction: 'paid', dryRun: false);

        static::assertFalse($output->isError());
        static::assertSame([$openTransaction->getId()], $applied);
        static::assertSame('skipped', $output->data['transactions'][0]['status']);
        static::assertFalse($output->data['transactions'][0]['executed']);
        static::assertStringContainsString('not available', $output->data['transactions'][0]['note']);
        static::assertSame('applied', $output->data['transactions'][1]['status']);
        static::assertTrue($output->data['transactions'][1]['executed']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testDryRunAppliesNothing(): void
    {
        $order = $this->buildOrder('open', 'open', 'open');
        $tool = $this->createToolWithContext(
            $order,
            Context::createDefaultContext(),
            ['cancel'],
            transition: static fn (): never => throw new \LogicException('A dry run must not apply a transition.'),
        );

        $output = ($tool)(orderNumber: '10001', orderAction: 'cancel', transactionAction: 'cancel', deliveryAction: 'cancel', dryRun: true);

        static::assertFalse($output->isError());
        static::assertArrayNotHasKey('status', $output->data['order']);
    }

    /**
     * @param list<string> $availableActions
     */
    private function createTool(
        ?OrderEntity $order,
        array $availableActions,
        bool $executeTransitions = false,
        bool $throwOnGetTransitions = false,
    ): OrderStateTool {
        return $this->createToolWithContext($order, Context::createDefaultContext(), $availableActions, $executeTransitions, $throwOnGetTransitions);
    }

    /**
     * @param list<string> $availableActions
     */
    private function createToolWithContext(
        ?OrderEntity $order,
        Context $context,
        array $availableActions,
        bool $executeTransitions = false,
        bool $throwOnGetTransitions = false,
        ?\Closure $transition = null,
        ?\Closure $availableActionsFor = null,
        bool $throwOnSecondSearch = false,
    ): OrderStateTool {
        $collection = new OrderCollection();
        if ($order !== null) {
            $collection->add($order);
        }

        $result = new EntitySearchResult('order', $collection->count(), $collection, null, new Criteria(), $context);

        $repository = static::createStub(EntityRepository::class);
        if ($throwOnSecondSearch) {
            $searches = 0;
            $repository->method('search')->willReturnCallback(static function () use (&$searches, $result): EntitySearchResult {
                if (++$searches > 1) {
                    throw new \RuntimeException('database gone');
                }

                return $result;
            });
        } else {
            $repository->method('search')->willReturn($result);
        }

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);

        if ($throwOnGetTransitions) {
            $stateMachineRegistry->method('getAvailableTransitions')
                ->willThrowException(new \RuntimeException('State machine not found'));
        } else {
            $availableActionsFor ??= static fn (): array => $availableActions;
            $stateMachineRegistry->method('getAvailableTransitions')->willReturnCallback(
                static fn (string $entityName, string $entityId): array => self::transitions($availableActionsFor($entityId)),
            );
        }

        if ($transition !== null) {
            $stateMachineRegistry->method('transition')->willReturnCallback($transition);
        } elseif ($executeTransitions) {
            $stateMachineRegistry->method('transition')->willReturn(new StateMachineStateCollection());
        }

        return new OrderStateTool(
            $registry,
            $contextProvider,
            new McpStateTransitionService($stateMachineRegistry),
            new McpToolErrorMapper(new NullLogger(), $registry),
        );
    }

    /**
     * @param list<string> $actions
     *
     * @return list<StateMachineTransitionEntity>
     */
    private static function transitions(array $actions): array
    {
        $transitions = [];
        foreach ($actions as $action) {
            $transition = new StateMachineTransitionEntity();
            $transition->setId(Uuid::randomHex());
            $transition->setActionName($action);
            $transition->setUniqueIdentifier(Uuid::randomHex());
            $toState = new StateMachineStateEntity();
            $toState->setTechnicalName($action . '_target');
            $transition->setToStateMachineState($toState);
            $transitions[] = $transition;
        }

        return $transitions;
    }

    private function buildOrder(string $orderState, string $transactionState, string $deliveryState): OrderEntity
    {
        $orderId = Uuid::randomHex();

        $state = new StateMachineStateEntity();
        $state->setId(Uuid::randomHex());
        $state->setTechnicalName($orderState);
        $state->setUniqueIdentifier(Uuid::randomHex());

        $transaction = $this->buildTransaction($transactionState);

        $delState = new StateMachineStateEntity();
        $delState->setId(Uuid::randomHex());
        $delState->setTechnicalName($deliveryState);
        $delState->setUniqueIdentifier(Uuid::randomHex());

        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setStateMachineState($delState);
        $delivery->setUniqueIdentifier(Uuid::randomHex());

        $order = new OrderEntity();
        $order->setId($orderId);
        $order->setOrderNumber('10001');
        $order->setStateMachineState($state);
        $order->setTransactions(new OrderTransactionCollection([$transaction]));
        $order->setDeliveries(new OrderDeliveryCollection([$delivery]));
        $order->setUniqueIdentifier($orderId);

        return $order;
    }

    private function buildTransaction(string $state): OrderTransactionEntity
    {
        $txState = new StateMachineStateEntity();
        $txState->setId(Uuid::randomHex());
        $txState->setTechnicalName($state);
        $txState->setUniqueIdentifier(Uuid::randomHex());

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setStateMachineState($txState);
        $transaction->setAmount(new CalculatedPrice(99.99, 99.99, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $transaction->setUniqueIdentifier($transaction->getId());

        return $transaction;
    }
}
