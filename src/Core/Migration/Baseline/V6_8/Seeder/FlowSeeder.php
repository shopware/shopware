<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class FlowSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        $ruleIds = $this->fetchIds($connection, 'rule', 'name');

        foreach ($this->load('flow') as $flow) {
            $sequences = $flow['sequences'];
            // a flow that is referenced by the code has the same id in every installation
            $flowId = isset($flow['id']) ? Uuid::fromHexToBytes($flow['id']) : $this->id();
            unset($flow['sequences'], $flow['id']);

            $this->insert($connection, 'flow', ['id' => $flowId, ...$flow]);

            $sequenceIds = [];
            foreach ($sequences as $index => $sequence) {
                $sequenceIds[$index] = $this->id();
                $sequence['parent_id'] = isset($sequence['parent']) ? $sequenceIds[$sequence['parent']] : null;
                $sequence['rule_id'] = isset($sequence['rule']) ? $ruleIds[$sequence['rule']] : null;
                if (isset($sequence['config'])) {
                    $sequence['config'] = $this->resolveReferences($connection, $sequence['config']);
                }
                unset($sequence['parent'], $sequence['rule']);

                $this->insert($connection, 'flow_sequence', ['id' => $sequenceIds[$index], 'flow_id' => $flowId, ...$sequence]);
            }
        }

        foreach ($this->load('flow_template') as $template) {
            $this->insert($connection, 'flow_template', [
                'id' => $this->id(),
                'name' => $template['name'],
                'config' => $this->resolveReferences($connection, $template['config']),
            ]);
        }
    }
}
