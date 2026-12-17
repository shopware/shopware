<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
final class MfaPolicy
{
    public function __construct(private readonly Connection $connection, private readonly LoggerInterface $logger)
    {
    }

    public function isRequired(string $id): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1
             FROM mfa_policy p JOIN user u ON u.id = ?
             LEFT JOIN acl_user_role ur ON ur.user_id = u.id AND ur.acl_role_id = p.role_id
             WHERE p.scope_id = \'all\' OR (p.scope_id = \'admin\' AND u.admin = 1) OR ur.user_id IS NOT NULL LIMIT 1',
            [Uuid::fromHexToBytes($id)]
        );
    }

    /**
     * @return list<array{scope: string, name: string, enabled: bool}>
     */
    public function rules(): array
    {
        $rules = [];
        $configured = $this->connection->fetchAllKeyValue('SELECT scope_id, 1 FROM mfa_policy');
        foreach ($this->scopes() as $scope => $name) {
            $rules[] = ['scope' => $scope, 'name' => $name, 'enabled' => isset($configured[$scope])];
        }

        return $rules;
    }

    /**
     * @param array<mixed> $rules
     */
    public function save(array $rules, string $actor): void
    {
        $scopes = $this->scopes();
        $seen = [];
        foreach ($rules as $rule) {
            if (!\is_array($rule) || !\is_string($rule['scope'] ?? null) || !isset($scopes[$rule['scope']]) || isset($seen[$rule['scope']])
                || !\is_bool($rule['enabled'] ?? null)) {
                throw ApiException::invalidMfaRule();
            }
            $seen[$rule['scope']] = true;
        }

        $this->connection->transactional(function () use ($rules, $actor): void {
            foreach ($rules as $rule) {
                $scope = $rule['scope'];
                if (!$rule['enabled']) {
                    $this->connection->delete('mfa_policy', ['scope_id' => $scope]);

                    continue;
                }

                $this->connection->executeStatement(
                    'INSERT INTO mfa_policy (scope_id, role_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE role_id = VALUES(role_id)',
                    [$scope, Uuid::isValid($scope) ? Uuid::fromHexToBytes($scope) : null]
                );
            }

            // Do not let an unenrolled administrator lock themselves out.
            if ($this->isRequired($actor) && !$this->connection->fetchOne('SELECT active FROM user_totp WHERE user_id = ?', [Uuid::fromHexToBytes($actor)])) {
                throw ApiException::invalidMfaRule();
            }
        });
        $this->logger->notice('Administration MFA policy changed', ['actor' => $actor, 'scopes' => array_keys($seen)]);
    }

    /**
     * @return array<string, string>
     */
    private function scopes(): array
    {
        return ['all' => '', 'admin' => ''] + $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(r.id)), r.name FROM acl_role r LEFT JOIN app a ON a.acl_role_id = r.id WHERE a.id IS NULL AND r.deleted_at IS NULL ORDER BY r.name'
        );
    }
}
