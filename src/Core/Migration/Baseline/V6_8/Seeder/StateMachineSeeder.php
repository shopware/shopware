<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class StateMachineSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        foreach ($this->load('state_machine') as $technicalName => $stateMachine) {
            $stateMachineId = $this->id();
            $this->insert($connection, 'state_machine', ['id' => $stateMachineId, 'technical_name' => $technicalName]);
            $this->translate($connection, 'state_machine_translation', ['state_machine_id' => $stateMachineId], $stateMachine['translations']);

            $stateIds = [];
            foreach ($stateMachine['states'] as $state => $translations) {
                $stateIds[$state] = $this->id();
                $this->insert($connection, 'state_machine_state', [
                    'id' => $stateIds[$state],
                    'technical_name' => $state,
                    'state_machine_id' => $stateMachineId,
                ]);
                $this->translate($connection, 'state_machine_state_translation', ['state_machine_state_id' => $stateIds[$state]], $translations);
            }

            foreach ($stateMachine['transitions'] as [$action, $from, $to]) {
                $this->insert($connection, 'state_machine_transition', [
                    'id' => $this->id(),
                    'action_name' => $action,
                    'state_machine_id' => $stateMachineId,
                    'from_state_id' => $stateIds[$from],
                    'to_state_id' => $stateIds[$to],
                ]);
            }

            $connection->update('state_machine', ['initial_state_id' => $stateIds[$stateMachine['initial_state']]], ['id' => $stateMachineId]);
        }
    }
}
