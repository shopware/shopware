<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Resource;

use Mcp\Capability\Attribute\McpResource;
use Mcp\Schema\Result\ReadResourceResult;
use Mcp\Server\RequestContext;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\System\StateMachine\StateMachineCollection;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpResource(
    uri: 'shopware://state-machines',
    name: 'shopware-state-machines',
    description: 'All state machines with their states and transitions. Use this to understand valid actions for shopware-state-transition.'
)]
class StateMachineResource
{
    /**
     * @internal
     *
     * @param EntityRepository<StateMachineCollection> $stateMachineRepository
     */
    public function __construct(
        private readonly EntityRepository $stateMachineRepository,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(?RequestContext $requestContext = null): ReadResourceResult
    {
        $criteria = new Criteria();
        $criteria->addAssociation('states');
        $criteria->addAssociation('transitions.fromStateMachineState');
        $criteria->addAssociation('transitions.toStateMachineState');

        $result = $this->stateMachineRepository->search($criteria, $this->contextProvider->getContext());

        $machines = [];
        foreach ($result->getEntities() as $machine) {
            $states = [];
            foreach ($machine->getStates() ?? [] as $state) {
                $states[] = [
                    'technicalName' => $state->getTechnicalName(),
                    'name' => $state->getName(),
                ];
            }

            $transitions = [];
            foreach ($machine->getTransitions() ?? [] as $transition) {
                $transitions[] = [
                    'actionName' => $transition->getActionName(),
                    'fromState' => $transition->getFromStateMachineState()?->getTechnicalName(),
                    'toState' => $transition->getToStateMachineState()?->getTechnicalName(),
                ];
            }

            $machines[] = [
                'technicalName' => $machine->getTechnicalName(),
                'name' => $machine->getName(),
                'states' => $states,
                'transitions' => $transitions,
            ];
        }

        return McpResourceCacheHint::read([
            'uri' => 'shopware://state-machines',
            'mimeType' => 'application/json',
            'text' => Json::encode($machines),
        ], $requestContext, McpResourceCacheHint::DEPLOYMENT_TTL_MS);
    }
}
