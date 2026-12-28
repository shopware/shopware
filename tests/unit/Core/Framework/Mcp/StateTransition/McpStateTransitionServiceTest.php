<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\StateTransition;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionEntity;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpStateTransitionService::class)]
class McpStateTransitionServiceTest extends TestCase
{
    private const AVAILABLE = [
        ['actionName' => 'process', 'toStateName' => 'in_progress'],
        ['actionName' => 'cancel', 'toStateName' => 'cancelled'],
    ];

    public function testAvailableTransitionsMapsActionAndTargetState(): void
    {
        $toState = new StateMachineStateEntity();
        $toState->setTechnicalName('in_progress');

        $withTarget = new StateMachineTransitionEntity();
        $withTarget->setUniqueIdentifier('a');
        $withTarget->setActionName('process');
        $withTarget->setToStateMachineState($toState);

        $withoutTarget = new StateMachineTransitionEntity();
        $withoutTarget->setUniqueIdentifier('b');
        $withoutTarget->setActionName('reopen');

        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects($this->once())
            ->method('getAvailableTransitions')
            ->with('order', 'id-1', 'paymentStateId', static::isInstanceOf(Context::class))
            ->willReturn([$withTarget, $withoutTarget]);

        $result = (new McpStateTransitionService($registry))
            ->availableTransitions('order', 'id-1', Context::createDefaultContext(), 'paymentStateId');

        static::assertSame([
            ['actionName' => 'process', 'toStateName' => 'in_progress'],
            ['actionName' => 'reopen', 'toStateName' => null],
        ], $result);
    }

    public function testAvailableTransitionsUsesTheDefaultStateField(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects($this->once())
            ->method('getAvailableTransitions')
            ->with('order', 'id-1', McpStateTransitionService::DEFAULT_STATE_FIELD)
            ->willReturn([]);

        static::assertSame([], (new McpStateTransitionService($registry))->availableTransitions('order', 'id-1', Context::createDefaultContext()));
    }

    public function testDryRunReportsValidityAndNeverTransitions(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects($this->never())->method('transition');

        $service = new McpStateTransitionService($registry);

        static::assertSame([
            'id' => 'id-1',
            'from' => 'open',
            'action' => 'cancel',
            'actionValid' => true,
            'availableTransitions' => self::AVAILABLE,
        ], $service->resolve('order', 'id-1', 'cancel', 'open', self::AVAILABLE, Context::createDefaultContext(), true));

        $result = $service->resolve('order', 'id-1', 'ship', 'open', self::AVAILABLE, Context::createDefaultContext(), true);
        static::assertFalse($result['actionValid']);
    }

    public function testUnavailableActionIsNotAppliedAndReportedAsNotExecuted(): void
    {
        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects($this->never())->method('transition');

        $result = (new McpStateTransitionService($registry))
            ->resolve('order', 'id-1', 'ship', 'open', self::AVAILABLE, Context::createDefaultContext(), false);

        static::assertSame([
            'id' => 'id-1',
            'from' => 'open',
            'action' => 'ship',
            'executed' => false,
            'note' => 'Transition "ship" not available from state "open"',
        ], $result);
    }

    public function testAvailableActionIsAppliedThroughTheRegistryOnTheGivenStateField(): void
    {
        $context = Context::createDefaultContext();

        $registry = $this->createMock(StateMachineRegistry::class);
        $registry->expects($this->once())
            ->method('transition')
            ->with(static::callback(static fn (Transition $transition): bool => $transition->getEntityName() === 'order_transaction'
                && $transition->getEntityId() === 'id-1'
                && $transition->getTransitionName() === 'process'
                && $transition->getStateFieldName() === 'paymentStateId'), $context);

        $result = (new McpStateTransitionService($registry))
            ->resolve('order_transaction', 'id-1', 'process', 'open', self::AVAILABLE, $context, false, 'paymentStateId');

        static::assertSame([
            'id' => 'id-1',
            'from' => 'open',
            'to' => 'in_progress',
            'action' => 'process',
            'executed' => true,
        ], $result);
    }
}
