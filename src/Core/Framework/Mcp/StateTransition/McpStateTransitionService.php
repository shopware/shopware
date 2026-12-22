<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\StateTransition;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\StateMachine\Transition;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * The transition logic the MCP state tools share: which transitions a record offers and how one of them is
 * previewed or applied. It goes through the StateMachineRegistry like the Admin API route
 * `/api/_action/state-machine/{entityName}/{entityId}/state/{transition}`, so the state change events fire.
 * It does not check privileges, the tool executor does that for the privileges a tool declares.
 */
#[Package('framework')]
class McpStateTransitionService
{
    public const DEFAULT_STATE_FIELD = 'stateId';

    public function __construct(private readonly StateMachineRegistry $stateMachineRegistry)
    {
    }

    /**
     * @return list<array{actionName: string, toStateName: string|null}>
     */
    public function availableTransitions(string $entityName, string $entityId, Context $context, string $stateField = self::DEFAULT_STATE_FIELD): array
    {
        $available = [];
        foreach ($this->stateMachineRegistry->getAvailableTransitions($entityName, $entityId, $stateField, $context) as $transition) {
            $available[] = [
                'actionName' => $transition->getActionName(),
                'toStateName' => $transition->getToStateMachineState()?->getTechnicalName(),
            ];
        }

        return $available;
    }

    /**
     * Previews or applies one action. An action the record does not offer is not applied and reported as
     * `executed: false`, it is up to the caller to treat that as a failure.
     *
     * @param list<array{actionName: string, toStateName: string|null}> $availableTransitions
     *
     * @return array<string, mixed>
     */
    public function resolve(
        string $entityName,
        string $entityId,
        string $action,
        string $currentState,
        array $availableTransitions,
        Context $context,
        bool $dryRun,
        string $stateField = self::DEFAULT_STATE_FIELD,
    ): array {
        $targetState = null;
        $actionValid = false;
        foreach ($availableTransitions as $available) {
            if ($available['actionName'] === $action) {
                $actionValid = true;
                $targetState = $available['toStateName'];

                break;
            }
        }

        if ($dryRun) {
            return [
                'id' => $entityId,
                'from' => $currentState,
                'action' => $action,
                'actionValid' => $actionValid,
                'availableTransitions' => $availableTransitions,
            ];
        }

        if (!$actionValid) {
            return [
                'id' => $entityId,
                'from' => $currentState,
                'action' => $action,
                'executed' => false,
                'note' => \sprintf('Transition "%s" not available from state "%s"', $action, $currentState),
            ];
        }

        $this->stateMachineRegistry->transition(new Transition($entityName, $entityId, $action, $stateField), $context);

        return [
            'id' => $entityId,
            'from' => $currentState,
            'to' => $targetState,
            'action' => $action,
            'executed' => true,
        ];
    }
}
