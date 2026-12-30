<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class RuleSeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        foreach ($this->load('rule') as $name => $rule) {
            $conditions = $rule['conditions'];
            unset($rule['conditions']);

            $ruleId = $this->id();
            $this->insert($connection, 'rule', ['id' => $ruleId, 'name' => $name, ...$rule]);
            $this->insertConditions($connection, $ruleId, null, $conditions);
        }
    }

    /**
     * @param list<array<string, mixed>> $conditions
     */
    private function insertConditions(Connection $connection, string $ruleId, ?string $parentId, array $conditions): void
    {
        foreach ($conditions as $condition) {
            $children = $condition['children'] ?? [];
            unset($condition['children']);

            $conditionId = $this->id();
            $this->insert($connection, 'rule_condition', ['id' => $conditionId, 'rule_id' => $ruleId, 'parent_id' => $parentId, ...$condition]);
            $this->insertConditions($connection, $ruleId, $conditionId, $children);
        }
    }
}
