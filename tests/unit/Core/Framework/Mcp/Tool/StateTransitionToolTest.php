<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StateMachineStateField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
use Shopware\Core\Framework\Mcp\Tool\StateTransitionTool;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateCollection;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionEntity;
use Shopware\Core\System\StateMachine\StateMachineException;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StateTransitionTool::class)]
class StateTransitionToolTest extends TestCase
{
    private string $recordId;

    private string $stateId;

    protected function setUp(): void
    {
        $this->recordId = Uuid::randomHex();
        $this->stateId = Uuid::randomHex();
    }

    public function testDryRunReturnsStateAndAvailableTransitionsAndWritesNothing(): void
    {
        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([$this->transition('cancel', 'cancelled')]);
        $stateMachineRegistry->expects($this->never())->method('transition');

        $result = $this->tool($stateMachineRegistry)($this->json([['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel']]));

        static::assertFalse($result->isError());
        static::assertTrue($result->meta['dryRun']);
        static::assertSame([[
            'index' => 0,
            'entity' => 'mcp_one_state',
            'stateField' => 'stateId',
            'id' => $this->recordId,
            'from' => 'open',
            'action' => 'cancel',
            'actionValid' => true,
            'availableTransitions' => [['actionName' => 'cancel', 'toStateName' => 'cancelled']],
        ]], $result->data['transitions']);
    }

    public function testAppliesEveryTransitionOneByOne(): void
    {
        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([$this->transition('cancel', 'cancelled')]);
        $stateMachineRegistry->expects($this->exactly(2))->method('transition')
            ->with(static::callback(static fn (Transition $transition): bool => $transition->getEntityName() === 'mcp_one_state' && $transition->getTransitionName() === 'cancel' && $transition->getStateFieldName() === 'stateId'))
            ->willReturn(new StateMachineStateCollection());

        $result = $this->tool($stateMachineRegistry)(
            $this->json([
                ['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel'],
                ['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel'],
            ]),
            dryRun: false,
        );

        static::assertFalse($result->isError(), (string) $result->error?->message);
        static::assertFalse($result->meta['dryRun']);
        static::assertSame([
            'index' => 0,
            'entity' => 'mcp_one_state',
            'stateField' => 'stateId',
            'id' => $this->recordId,
            'action' => 'cancel',
            'status' => 'applied',
            'from' => 'open',
            'to' => 'cancelled',
        ], $result->data['transitions'][0]);
        static::assertSame(['applied', 'applied'], array_column($result->data['transitions'], 'status'));
    }

    public function testAnInvalidTransitionAppliesNothing(): void
    {
        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([$this->transition('cancel', 'cancelled')]);
        $stateMachineRegistry->expects($this->never())->method('transition');

        $result = $this->tool($stateMachineRegistry)(
            $this->json([
                ['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel'],
                ['entity' => 'mcp_one_state', 'id' => Uuid::randomHex(), 'action' => 'reopen'],
            ]),
            dryRun: false,
        );

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertStringContainsString('Nothing was changed', $result->error->message);
        static::assertSame(1, $result->error->details['index']);
        static::assertSame('open', $result->error->details['currentState']);
        static::assertSame([['actionName' => 'cancel', 'toStateName' => 'cancelled']], $result->error->details['availableTransitions']);
        static::assertSame([true, false], array_column($result->error->details['transitions'], 'actionValid'));
    }

    public function testAFailureKeepsWhatWasAppliedAndDoesNotAttemptTheRest(): void
    {
        $calls = 0;
        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([$this->transition('cancel', 'cancelled')]);
        $stateMachineRegistry->expects($this->exactly(2))->method('transition')->willReturnCallback(function () use (&$calls): StateMachineStateCollection {
            if (++$calls === 2) {
                throw StateMachineException::stateMachineTransitionLocked('mcp_one_state', $this->recordId);
            }

            return new StateMachineStateCollection();
        });

        $ids = [$this->recordId, Uuid::randomHex(), Uuid::randomHex()];
        $result = $this->tool($stateMachineRegistry)(
            $this->json(array_map(static fn (string $id): array => ['entity' => 'mcp_one_state', 'id' => $id, 'action' => 'cancel'], $ids)),
            dryRun: false,
        );

        static::assertSame(McpToolError::TOOL_ERROR, $result->error?->code);
        static::assertStringContainsString('transitions[1]: State machine transition for entity "mcp_one_state"', $result->error->message);
        static::assertStringContainsString('Applied before it and kept: 1. Not attempted: 1.', $result->error->message);
        static::assertSame(1, $result->error->details['index']);
        static::assertSame($ids[1], $result->error->details['id']);

        $transitions = $result->error->details['transitions'];
        static::assertSame(['applied', 'failed', 'notAttempted'], array_column($transitions, 'status'));
        static::assertSame($ids, array_column($transitions, 'id'));
        static::assertSame('cancelled', $transitions[0]['to']);
        static::assertSame(McpToolError::TOOL_ERROR, $transitions[1]['error']['code']);
        static::assertStringContainsString('is locked', $transitions[1]['error']['message']);
        static::assertSame(['index' => 2, 'entity' => 'mcp_one_state', 'stateField' => 'stateId', 'id' => $ids[2], 'action' => 'cancel', 'status' => 'notAttempted'], $transitions[2]);
    }

    public function testATransitionWhoseEventSubscriberFailsIsReportedAsApplied(): void
    {
        // StateMachineRegistry::transition() commits the new state before it dispatches the transition events,
        // so a failing subscriber leaves the record in its new state.
        $cancelledStateId = Uuid::randomHex();
        $currentStateId = $this->stateId;

        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([$this->transition('cancel', 'cancelled')]);
        $stateMachineRegistry->method('transition')->willReturnCallback(static function () use (&$currentStateId, $cancelledStateId): never {
            $currentStateId = $cancelledStateId;

            throw new \RuntimeException('subscriber failed');
        });

        $context = Context::createDefaultContext();
        $repository = static::createStub(EntityRepository::class);
        $recordId = $this->recordId;
        $repository->method('search')->willReturnCallback(static function () use (&$currentStateId, $recordId, $context): EntitySearchResult {
            return new EntitySearchResult(
                'array',
                1,
                new EntityCollection([new ArrayEntity(['id' => $recordId, 'stateId' => $currentStateId])]),
                null,
                new Criteria(),
                $context,
            );
        });

        $ids = [$this->recordId, Uuid::randomHex()];
        $result = $this->tool(
            $stateMachineRegistry,
            repository: $repository,
            stateRepository: $this->stateRepository($context, [$cancelledStateId => 'cancelled']),
        )(
            $this->json(array_map(static fn (string $id): array => ['entity' => 'mcp_one_state', 'id' => $id, 'action' => 'cancel'], $ids)),
            dryRun: false,
        );

        static::assertSame(McpToolError::INTERNAL_ERROR, $result->error?->code);
        static::assertStringContainsString('transitions[0]: The transition was applied, but a step after it failed:', $result->error->message);
        static::assertStringContainsString('Applied and kept: 1. Not attempted: 1.', $result->error->message);

        $transitions = $result->error->details['transitions'];
        static::assertSame(['applied', 'notAttempted'], array_column($transitions, 'status'));
        static::assertSame('open', $transitions[0]['from']);
        static::assertSame('cancelled', $transitions[0]['to']);
        static::assertSame(McpToolError::INTERNAL_ERROR, $transitions[0]['error']['code']);
    }

    public function testAConcurrentStateChangeIsNotReportedAsApplied(): void
    {
        // The transition throws without writing, while another request moves the record to a state that is not
        // the target of the action: it is no transition of this call.
        $otherStateId = Uuid::randomHex();
        $currentStateId = $this->stateId;

        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([$this->transition('cancel', 'cancelled')]);
        $stateMachineRegistry->method('transition')->willReturnCallback(static function () use (&$currentStateId, $otherStateId): never {
            $currentStateId = $otherStateId;

            throw StateMachineException::illegalStateTransition('open', 'cancel', []);
        });

        $context = Context::createDefaultContext();
        $recordId = $this->recordId;
        $repository = static::createStub(EntityRepository::class);
        $repository->method('search')->willReturnCallback(static fn (): EntitySearchResult => new EntitySearchResult(
            'array',
            1,
            new EntityCollection([new ArrayEntity(['id' => $recordId, 'stateId' => $currentStateId])]),
            null,
            new Criteria(),
            $context,
        ));

        $result = $this->tool(
            $stateMachineRegistry,
            repository: $repository,
            stateRepository: $this->stateRepository($context, [$otherStateId => 'refunded']),
        )(
            $this->json([['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel']]),
            dryRun: false,
        );

        static::assertTrue($result->isError());
        static::assertStringNotContainsString('was applied', $result->error->message);
        static::assertSame(['failed'], array_column($result->error->details['transitions'], 'status'));
        static::assertArrayNotHasKey('to', $result->error->details['transitions'][0]);
    }

    public function testATransitionIsIndeterminateWhenTheRecordCannotBeReadAgain(): void
    {
        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([$this->transition('cancel', 'cancelled')]);
        $stateMachineRegistry->method('transition')->willThrowException(new \RuntimeException('subscriber failed'));

        $context = Context::createDefaultContext();
        $searches = 0;
        $recordId = $this->recordId;
        $stateId = $this->stateId;
        $repository = static::createStub(EntityRepository::class);
        $repository->method('search')->willReturnCallback(static function () use (&$searches, $recordId, $stateId, $context): EntitySearchResult {
            // The two records are read for the preview, the first one again when it is applied, then the read after the failure fails.
            if (++$searches > 3) {
                throw new \RuntimeException('database gone');
            }

            return new EntitySearchResult('array', 1, new EntityCollection([new ArrayEntity(['id' => $recordId, 'stateId' => $stateId])]), null, new Criteria(), $context);
        });

        $ids = [$this->recordId, Uuid::randomHex()];
        $result = $this->tool($stateMachineRegistry, repository: $repository, stateRepository: $this->stateRepository($context, [$this->stateId => 'open']))(
            $this->json(array_map(static fn (string $id): array => ['entity' => 'mcp_one_state', 'id' => $id, 'action' => 'cancel'], $ids)),
            dryRun: false,
        );

        static::assertTrue($result->isError());
        static::assertStringContainsString('It could not be checked whether this transition was applied', $result->error->message);
        static::assertSame(['indeterminate', 'notAttempted'], array_column($result->error->details['transitions'], 'status'));
        static::assertArrayNotHasKey('to', $result->error->details['transitions'][0]);
    }

    public function testAnActionTheRecordNoLongerOffersFailsThatTransition(): void
    {
        // The check up front only reads the record once and passes, as the second action depends on the state the first one leaves.
        // While applying, the record is in its new state and no longer offers the second action.
        $calls = 0;
        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturnCallback(function () use (&$calls): array {
            ++$calls;

            return $calls === 3 ? [] : [$this->transition('cancel', 'cancelled')];
        });
        $stateMachineRegistry->expects($this->once())->method('transition')->willReturn(new StateMachineStateCollection());

        $result = $this->tool($stateMachineRegistry)(
            $this->json([
                ['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel'],
                ['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel'],
            ]),
            dryRun: false,
        );

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertSame(1, $result->error->details['index']);
        static::assertSame([], $result->error->details['availableTransitions']);
        static::assertSame(['applied', 'failed'], array_column($result->error->details['transitions'], 'status'));
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->details['transitions'][1]['error']['code']);
    }

    public function testAnUnexpectedErrorFailsTheTransitionWithoutItsMessage(): void
    {
        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([$this->transition('cancel', 'cancelled')]);
        $stateMachineRegistry->method('transition')->willThrowException(new \RuntimeException('boom'));

        $result = $this->tool($stateMachineRegistry)(
            $this->json([['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel']]),
            dryRun: false,
        );

        static::assertSame(McpToolError::INTERNAL_ERROR, $result->error?->code);
        static::assertStringNotContainsString('boom', $result->error->message);
        static::assertSame(['failed'], array_column($result->error->details['transitions'], 'status'));
    }

    public function testAMissingRecordIsNotFound(): void
    {
        $result = $this->tool(record: false)($this->json([['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel']]));

        static::assertSame(McpToolError::NOT_FOUND, $result->error?->code);
        static::assertSame(0, $result->error->details['index']);
    }

    public function testAPreviewMapsAnErrorWhileReadingTheTransitionsWithTheErrorMapper(): void
    {
        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willThrowException(new MissingPrivilegeException(['order:read']));

        $result = $this->tool($stateMachineRegistry)($this->json([['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel']]));

        static::assertSame(McpToolError::MISSING_PRIVILEGE, $result->error?->code);
        static::assertStringStartsWith('transitions[0]: ', $result->error->message);
        static::assertSame(0, $result->error->details['index']);
    }

    public function testAStateMachineErrorWhileReadingTheTransitionsIsAToolError(): void
    {
        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willThrowException(StateMachineException::stateMachineNotFound('mcp.state'));

        $result = $this->tool($stateMachineRegistry)($this->json([['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel']]));

        static::assertSame(McpToolError::TOOL_ERROR, $result->error?->code);
        static::assertStringStartsWith('transitions[0]: ', $result->error->message);
        static::assertStringContainsString('mcp.state', $result->error->message);
        static::assertSame(0, $result->error->details['index']);
    }

    public function testARecordWithoutAStateIsInAnUnknownState(): void
    {
        $context = Context::createDefaultContext();
        $repository = static::createStub(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'array',
            1,
            new EntityCollection([new ArrayEntity(['id' => $this->recordId, 'stateId' => null])]),
            null,
            new Criteria(),
            $context,
        ));

        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([]);

        $result = $this->tool($stateMachineRegistry, repository: $repository)($this->json([['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel']]));

        static::assertFalse($result->isError(), (string) $result->error?->message);
        static::assertSame('unknown', $result->data['transitions'][0]['from']);
    }

    public function testAStateFieldIsRequiredWhenTheEntityHasSeveral(): void
    {
        $result = $this->tool()($this->json([['entity' => 'mcp_two_states', 'id' => $this->recordId, 'action' => 'cancel']]));

        $this->assertInvalid($result, 'has several state fields (stateId, paymentStateId), set "stateField"');
    }

    public function testTheStateFieldPicksTheStateMachine(): void
    {
        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->expects($this->once())->method('getAvailableTransitions')
            ->with('mcp_two_states', $this->recordId, 'paymentStateId')
            ->willReturn([$this->transition('pay', 'paid')]);

        $result = $this->tool($stateMachineRegistry)($this->json([['entity' => 'mcp_two_states', 'id' => $this->recordId, 'action' => 'pay', 'stateField' => 'paymentStateId']]));

        static::assertFalse($result->isError(), (string) $result->error?->message);
        static::assertSame('paymentStateId', $result->data['transitions'][0]['stateField']);
        static::assertTrue($result->data['transitions'][0]['actionValid']);
    }

    /**
     * @param array<int|string, mixed> $transitions
     */
    #[DataProvider('invalidTransitionsProvider')]
    public function testInvalidTransitionsAreRejectedBeforeAnythingIsRead(array|string $transitions, string $message): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('search');

        $stateMachineRegistry = $this->createMock(StateMachineRegistry::class);
        $stateMachineRegistry->expects($this->never())->method('transition');

        $result = $this->tool($stateMachineRegistry, repository: $repository)(\is_string($transitions) ? $transitions : $this->json($transitions), dryRun: false);

        $this->assertInvalid($result, $message);
    }

    /**
     * @return iterable<string, array{array<int|string, mixed>|string, string}>
     */
    public static function invalidTransitionsProvider(): iterable
    {
        $id = '0192d6a0e8b97a8aa5c1e4b7a3c11111';

        yield 'no json' => ['{nope', 'transitions'];
        yield 'an empty list' => [[], 'Provide at least one transition'];
        yield 'more transitions than a call takes' => [
            array_fill(0, StateTransitionTool::MAX_TRANSITIONS + 1, ['entity' => 'mcp_one_state', 'id' => $id, 'action' => 'cancel']),
            'Got 101 transitions, a call takes at most 100',
        ];
        yield 'an unknown key' => [[['entity' => 'mcp_one_state', 'id' => $id, 'action' => 'cancel', 'state_field' => 'stateId']], 'transitions[0]: Unknown field "state_field", a transition has "entity", "id", "action", "stateField". Did you mean "stateField"?'];
        yield 'a record that is no object' => [['order'], 'transitions[0]: Expected an object'];
        yield 'no action' => [[['entity' => 'mcp_one_state', 'id' => $id]], '"entity", "id" and "action" are required strings'];
        yield 'an action that is no string' => [[['entity' => 'mcp_one_state', 'id' => $id, 'action' => 5]], 'required strings'];
        yield 'a state field that is no string' => [[['entity' => 'mcp_one_state', 'id' => $id, 'action' => 'cancel', 'stateField' => 5]], 'required strings'];
        yield 'an id that is no uuid' => [[['entity' => 'mcp_one_state', 'id' => 'abc', 'action' => 'cancel']], '"id" "abc" is not a valid id'];
        yield 'an unknown entity' => [[['entity' => 'nope', 'id' => $id, 'action' => 'cancel']], 'Entity "nope" not found'];
        yield 'an unknown entity close to a known one' => [[['entity' => 'mcp_one_states', 'id' => $id, 'action' => 'cancel']], 'Entity "mcp_one_states" not found. Did you mean "mcp_one_state"?'];
        yield 'an entity without a state machine' => [[['entity' => 'mcp_no_state', 'id' => $id, 'action' => 'cancel']], 'Entity "mcp_no_state" has no state machine'];
        yield 'a state field the entity does not have' => [[['entity' => 'mcp_one_state', 'id' => $id, 'action' => 'cancel', 'stateField' => 'other']], 'has no state field "other", its state fields are: stateId'];
        yield 'every wrong record is listed' => [[['entity' => 'nope', 'id' => $id, 'action' => 'cancel'], ['entity' => 'mcp_one_state', 'id' => 'abc', 'action' => 'cancel']], 'transitions[0]: Entity "nope" not found. Use the shopware://entities resource for available entity names. transitions[1]'];
    }

    public function testASingleObjectIsTreatedAsOneTransition(): void
    {
        $stateMachineRegistry = static::createStub(StateMachineRegistry::class);
        $stateMachineRegistry->method('getAvailableTransitions')->willReturn([]);

        $result = $this->tool($stateMachineRegistry)(json_encode(['entity' => 'mcp_one_state', 'id' => $this->recordId, 'action' => 'cancel'], \JSON_THROW_ON_ERROR));

        static::assertFalse($result->isError(), (string) $result->error?->message);
        static::assertCount(1, $result->data['transitions']);
        static::assertFalse($result->data['transitions'][0]['actionValid']);
    }

    private function assertInvalid(McpToolResult $result, string $message): void
    {
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertStringContainsString($message, $result->error->message);
    }

    /**
     * @param array<int|string, mixed> $transitions
     */
    private function json(array $transitions): string
    {
        return json_encode($transitions, \JSON_THROW_ON_ERROR);
    }

    private function transition(string $action, string $toState): StateMachineTransitionEntity
    {
        $to = new StateMachineStateEntity();
        $to->setTechnicalName($toState);

        $transition = new StateMachineTransitionEntity();
        $transition->setUniqueIdentifier(Uuid::randomHex());
        $transition->setActionName($action);
        $transition->setToStateMachineState($to);

        return $transition;
    }

    /**
     * @param EntityRepository<EntityCollection<ArrayEntity>>|null $repository
     * @param EntityRepository<StateMachineStateCollection>|null $stateRepository
     */
    private function tool(
        ?StateMachineRegistry $stateMachineRegistry = null,
        bool $record = true,
        ?EntityRepository $repository = null,
        ?EntityRepository $stateRepository = null,
    ): StateTransitionTool {
        $context = Context::createDefaultContext();

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturnCallback(static fn (string $name): bool => \in_array($name, ['mcp_one_state', 'mcp_two_states', 'mcp_no_state'], true));
        $registry->method('getDefinitions')->willReturn([new McpOneStateDefinition(), new McpTwoStatesDefinition(), new McpNoStateDefinition()]);
        $registry->method('getByEntityName')->willReturnCallback(static function (string $name): EntityDefinition {
            $definition = match ($name) {
                'mcp_one_state' => new McpOneStateDefinition(),
                'mcp_two_states' => new McpTwoStatesDefinition(),
                default => new McpNoStateDefinition(),
            };
            $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

            return $definition;
        });

        $repository ??= $this->repository($record, $context);
        $stateRepository ??= $this->stateRepository($context);
        $registry->method('getRepository')->willReturnCallback(static fn (string $name): EntityRepository => $name === 'state_machine_state' ? $stateRepository : $repository);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        return new StateTransitionTool(
            $registry,
            $contextProvider,
            new McpStateTransitionService($stateMachineRegistry ?? static::createStub(StateMachineRegistry::class)),
            new McpToolErrorMapper(new NullLogger(), $registry),
        );
    }

    /**
     * @return EntityRepository<EntityCollection<ArrayEntity>>
     */
    private function repository(bool $record, Context $context): EntityRepository
    {
        $entities = new EntityCollection();
        if ($record) {
            $entities->add(new ArrayEntity(['id' => $this->recordId, 'stateId' => $this->stateId, 'paymentStateId' => $this->stateId]));
        }

        $repository = static::createStub(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult('array', $entities->count(), $entities, null, new Criteria(), $context));

        return $repository;
    }

    /**
     * @param array<string, string> $moreStates technical names by state id, next to the open state of every record
     *
     * @return EntityRepository<StateMachineStateCollection>
     */
    private function stateRepository(Context $context, array $moreStates = []): EntityRepository
    {
        $states = new StateMachineStateCollection();
        foreach ([$this->stateId => 'open'] + $moreStates as $id => $technicalName) {
            $state = new StateMachineStateEntity();
            $state->setUniqueIdentifier($id);
            $state->setTechnicalName($technicalName);
            $states->add($state);
        }

        $repository = static::createStub(EntityRepository::class);
        $repository->method('search')->willReturnCallback(static function (Criteria $criteria) use ($states, $context): EntitySearchResult {
            $found = $states->filter(static fn (StateMachineStateEntity $state): bool => \in_array($state->getUniqueIdentifier(), $criteria->getIds(), true));

            return new EntitySearchResult('state_machine_state', $found->count(), $found, null, $criteria, $context);
        });

        return $repository;
    }
}

/**
 * @internal
 */
class McpOneStateDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'mcp_one_state';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new StateMachineStateField('state_id', 'stateId', 'mcp.state'),
        ]);
    }
}

/**
 * @internal
 */
class McpTwoStatesDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'mcp_two_states';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new StateMachineStateField('state_id', 'stateId', 'mcp.state'),
            new StateMachineStateField('payment_state_id', 'paymentStateId', 'mcp.payment_state'),
        ]);
    }
}

/**
 * @internal
 */
class McpNoStateDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'mcp_no_state';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
        ]);
    }
}
