<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Tool;

use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
use Shopware\Core\Framework\Mcp\Tool\StateTransitionTool;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Event\StateMachineTransitionEvent;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\Test\Integration\Builder\Customer\CustomerBuilder;
use Shopware\Core\Test\Integration\Builder\Order\OrderBuilder;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Framework\Mcp\Scenario\McpScenarioTestCase;

/**
 * @internal
 */
#[Package('framework')]
class StateTransitionToolIntegrationTest extends McpScenarioTestCase
{
    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ids = new IdsCollection();
        $this->createOrder();
    }

    public function testMovesOrderTransactionAndDeliveryInOneCall(): void
    {
        $transitions = $this->transitions([
            ['order', 'order', 'process'],
            ['order_transaction', 'transaction', 'paid'],
            ['order_delivery', 'delivery', 'ship'],
        ]);

        $preview = $this->assertToolSucceeded(($this->stateTransitionTool)($transitions));
        static::assertTrue($preview->meta['dryRun']);
        static::assertCount(3, $preview->data['transitions']);
        static::assertSame('open', $preview->data['transitions'][0]['from']);
        static::assertTrue($preview->data['transitions'][0]['actionValid']);
        static::assertSame('stateId', $preview->data['transitions'][0]['stateField']);
        static::assertContains('process', array_column($preview->data['transitions'][0]['availableTransitions'], 'actionName'));
        static::assertSame('open', $this->stateOf('order', 'order'));

        $result = $this->assertToolSucceeded(($this->stateTransitionTool)($transitions, dryRun: false));

        static::assertFalse($result->meta['dryRun']);
        static::assertSame(['in_progress', 'paid', 'shipped'], array_column($result->data['transitions'], 'to'));
        static::assertSame(['applied', 'applied', 'applied'], array_column($result->data['transitions'], 'status'));
        static::assertSame('in_progress', $this->stateOf('order', 'order'));
        static::assertSame('paid', $this->stateOf('order_transaction', 'transaction'));
        static::assertSame('shipped', $this->stateOf('order_delivery', 'delivery'));
    }

    public function testMovesACaptureAndARefundOnTheirOwn(): void
    {
        $capture = $this->assertToolSucceeded(($this->stateTransitionTool)(
            $this->transitions([['order_transaction_capture', 'capture', 'complete']]),
            dryRun: false,
        ));

        static::assertSame('completed', $capture->data['transitions'][0]['to']);
        static::assertSame('completed', $this->stateOf('order_transaction_capture', 'capture'));
        static::assertSame('open', $this->stateOf('order', 'order'));

        $refund = $this->assertToolSucceeded(($this->stateTransitionTool)(
            $this->transitions([['order_transaction_capture_refund', 'refund', 'process']]),
            dryRun: false,
        ));

        static::assertSame('in_progress', $refund->data['transitions'][0]['to']);
        static::assertSame('in_progress', $this->stateOf('order_transaction_capture_refund', 'refund'));
    }

    public function testDryRunChangesNothing(): void
    {
        $result = $this->assertToolSucceeded(($this->stateTransitionTool)($this->transitions([
            ['order', 'order', 'cancel'],
            ['order_delivery', 'delivery', 'no_such_action'],
        ])));

        static::assertTrue($result->data['transitions'][0]['actionValid']);
        static::assertFalse($result->data['transitions'][1]['actionValid']);
        static::assertSame('open', $this->stateOf('order', 'order'));
        static::assertSame('open', $this->stateOf('order_delivery', 'delivery'));
    }

    public function testDryRunLeavesLaterTransitionsOfTheSameRecordToTheApply(): void
    {
        $transitions = $this->transitions([
            ['order', 'order', 'process'],
            ['order', 'order', 'complete'],
        ]);

        $preview = $this->assertToolSucceeded(($this->stateTransitionTool)($transitions));

        static::assertTrue($preview->data['transitions'][0]['actionValid']);
        static::assertNull($preview->data['transitions'][1]['actionValid']);
        static::assertSame(1, $preview->data['transitions'][1]['index']);
        static::assertNotSame('', $preview->data['transitions'][1]['note']);
        static::assertSame('open', $this->stateOf('order', 'order'));

        $result = $this->assertToolSucceeded(($this->stateTransitionTool)($transitions, dryRun: false));

        static::assertSame(['in_progress', 'completed'], array_column($result->data['transitions'], 'to'));
        static::assertSame('completed', $this->stateOf('order', 'order'));
    }

    public function testAFailureKeepsWhatWasAppliedAndSkipsTheRest(): void
    {
        // The second "process" on the order fails only once the first one is applied. Each transition is
        // its own unit, so the first one stays applied and the one after the failure is not attempted.
        $error = $this->assertToolFailed(($this->stateTransitionTool)($this->transitions([
            ['order', 'order', 'process'],
            ['order', 'order', 'process'],
            ['order_transaction', 'transaction', 'paid'],
        ]), dryRun: false));

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $error->code);
        static::assertSame(1, $error->details['index']);
        static::assertSame('in_progress', $error->details['currentState']);
        static::assertSame(['applied', 'failed', 'notAttempted'], array_column($error->details['transitions'], 'status'));
        static::assertSame('in_progress', $this->stateOf('order', 'order'));
        static::assertSame('open', $this->stateOf('order_transaction', 'transaction'));
    }

    public function testAListenerThatThrowsAfterTheStateIsWrittenReportsTheTransitionAsApplied(): void
    {
        // StateMachineRegistry writes the state before it dispatches the transition events, so a throwing
        // listener (a flow, a subscriber) leaves the transition applied. The tool must report it as applied.
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            StateMachineTransitionEvent::class,
            static function (): void {
                throw new \RuntimeException('Listener failed after the transition.');
            },
            once: true,
        );

        $error = $this->assertToolFailed(($this->stateTransitionTool)($this->transitions([
            ['order', 'order', 'process'],
            ['order_transaction', 'transaction', 'paid'],
        ]), dryRun: false));

        static::assertSame(0, $error->details['index']);
        static::assertStringContainsString('The transition was applied, but a step after it failed', $error->message);
        static::assertSame(['applied', 'notAttempted'], array_column($error->details['transitions'], 'status'));
        static::assertSame('in_progress', $error->details['transitions'][0]['to']);
        static::assertSame(McpToolError::INTERNAL_ERROR, $error->details['transitions'][0]['error']['code']);
        static::assertSame('in_progress', $this->stateOf('order', 'order'));
        static::assertSame('open', $this->stateOf('order_transaction', 'transaction'));
    }

    public function testActionUnavailableFromTheStartChangesNothing(): void
    {
        $error = $this->assertToolFailed(($this->stateTransitionTool)($this->transitions([
            ['order', 'order', 'process'],
            ['order_delivery', 'delivery', 'no_such_action'],
        ]), dryRun: false));

        static::assertSame(1, $error->details['index']);
        static::assertSame([true, false], array_column($error->details['transitions'], 'actionValid'));
        static::assertSame('open', $this->stateOf('order', 'order'));
    }

    public function testUnknownRecordIsNotFound(): void
    {
        $error = $this->assertToolFailed(($this->stateTransitionTool)(json_encode([
            ['entity' => 'order', 'id' => Uuid::randomHex(), 'action' => 'process'],
        ], \JSON_THROW_ON_ERROR), dryRun: false));

        static::assertSame(McpToolError::NOT_FOUND, $error->code);
    }

    public function testEntityWithoutStateMachineIsRejected(): void
    {
        $error = $this->assertToolFailed(($this->stateTransitionTool)(json_encode([
            ['entity' => 'product', 'id' => Uuid::randomHex(), 'action' => 'process'],
        ], \JSON_THROW_ON_ERROR)));

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $error->code);
        static::assertStringContainsString('has no state machine', $error->message);
    }

    public function testRunsWithExactlyTheDeclaredPrivileges(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['order:read', 'order:update', 'order_delivery:read', 'order_delivery:update']);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]));

        $container = static::getContainer();
        $tool = new StateTransitionTool(
            $container->get(DefinitionInstanceRegistry::class),
            $contextProvider,
            new McpStateTransitionService($container->get(StateMachineRegistry::class)),
            $container->get(McpToolErrorMapper::class),
        );
        $transitions = $this->transitions([['order', 'order', 'process'], ['order_delivery', 'delivery', 'ship']]);

        $this->assertToolSucceeded($tool($transitions));
        $this->assertToolSucceeded($tool($transitions, dryRun: false));

        static::assertSame('in_progress', $this->stateOf('order', 'order'));
        static::assertSame('shipped', $this->stateOf('order_delivery', 'delivery'));
    }

    /**
     * @param list<array{string, string, string}> $transitions entity, key of the id in the fixture, action
     */
    private function transitions(array $transitions): string
    {
        return json_encode(array_map(
            fn (array $transition): array => ['entity' => $transition[0], 'id' => $this->ids->get($transition[1]), 'action' => $transition[2]],
            $transitions,
        ), \JSON_THROW_ON_ERROR);
    }

    private function stateOf(string $entity, string $key): string
    {
        $repository = static::getContainer()->get($entity . '.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        $record = $repository->search((new Criteria([$this->ids->get($key)]))->addAssociation('stateMachineState'), Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($record);

        $state = $record->get('stateMachineState');
        static::assertInstanceOf(StateMachineStateEntity::class, $state);

        return $state->getTechnicalName();
    }

    private function createOrder(): void
    {
        $ids = $this->ids;

        $customer = (new CustomerBuilder($ids, 'cust'))
            ->add('email', 'mcp-state-transition@example.com')
            ->add('password', TestDefaults::HASHED_PASSWORD)
            ->build();

        static::getContainer()->get('customer.repository')->create([$customer], Context::createDefaultContext());

        $orderNumber = 'MCP-ST-' . Uuid::randomHex();

        $order = (new OrderBuilder($ids, $orderNumber))
            ->add('orderCustomer', [
                'id' => $ids->get('orderCustomer'),
                'customerId' => $ids->get('cust'),
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'email' => 'mcp-state-transition@example.com',
            ])
            ->addAddress('billing-address')
            ->addTransaction('transaction', [
                'captures' => [[
                    'id' => $ids->create('capture'),
                    'stateId' => $this->getStateMachineState('order_transaction_capture.state', 'pending'),
                    'amount' => new CalculatedPrice(200, 200, new CalculatedTaxCollection(), new TaxRuleCollection()),
                    'refunds' => [[
                        'id' => $ids->create('refund'),
                        'stateId' => $this->getStateMachineState('order_transaction_capture_refund.state', 'open'),
                        'amount' => new CalculatedPrice(200, 200, new CalculatedTaxCollection(), new TaxRuleCollection()),
                    ]],
                ]],
            ])
            ->add('deliveries', [[
                'id' => $ids->create('delivery'),
                'stateId' => $this->getStateMachineState(OrderDeliveryStates::STATE_MACHINE, OrderDeliveryStates::STATE_OPEN),
                'shippingMethodId' => $this->getValidShippingMethodId(),
                'shippingCosts' => ['unitPrice' => 0, 'totalPrice' => 0, 'quantity' => 1, 'calculatedTaxes' => [], 'taxRules' => []],
                'shippingDateEarliest' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'shippingDateLatest' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'shippingOrderAddress' => [
                    'firstName' => 'Max',
                    'lastName' => 'Mustermann',
                    'city' => 'Berlin',
                    'street' => 'Teststr. 1',
                    'zipcode' => '10115',
                    'country' => ['id' => $ids->create('country'), 'name' => 'Germany'],
                ],
            ]])
            ->build();

        static::getContainer()->get('order.repository')->upsert([$order], Context::createDefaultContext());

        $ids->set('order', $ids->get($orderNumber));
    }
}
