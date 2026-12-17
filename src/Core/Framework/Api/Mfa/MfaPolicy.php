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

    /**
     * Null means optional, zero means a fresh proof at every login.
     */
    public function maxAge(string $id): ?int
    {
        $age = $this->connection->fetchOne(
            'SELECT MIN(p.max_age_minutes)
             FROM mfa_policy p JOIN user u ON u.id = ?
             LEFT JOIN acl_user_role ur ON ur.user_id = u.id AND ur.acl_role_id = p.role_id
             WHERE p.scope_id = \'all\' OR (p.scope_id = \'admin\' AND u.admin = 1) OR ur.user_id IS NOT NULL',
            [Uuid::fromHexToBytes($id)]
        );

        return $age === null ? null : (int) $age;
    }

    /**
     * @return list<array{scope: string, name: string, minutes: int|null}>
     */
    public function rules(): array
    {
        $rules = [];
        $configured = $this->connection->fetchAllKeyValue('SELECT scope_id, max_age_minutes FROM mfa_policy');
        foreach ($this->scopes() as $scope => $name) {
            $rules[] = ['scope' => $scope, 'name' => $name, 'minutes' => isset($configured[$scope]) ? (int) $configured[$scope] : null];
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
                || !\array_key_exists('minutes', $rule) || ($rule['minutes'] !== null && (!\is_int($rule['minutes']) || $rule['minutes'] < 0 || $rule['minutes'] > 525600))) {
                throw ApiException::invalidMfaRule();
            }
            $seen[$rule['scope']] = true;
        }

        $this->connection->transactional(function () use ($rules, $actor): void {
            $changed = false;
            foreach ($rules as $rule) {
                $scope = $rule['scope'];
                $current = $this->connection->fetchOne('SELECT max_age_minutes FROM mfa_policy WHERE scope_id = ? FOR UPDATE', [$scope]);
                if (($current === false ? null : (int) $current) === $rule['minutes']) {
                    continue;
                }
                $changed = true;
                $this->connection->delete('mfa_policy', ['scope_id' => $scope]);
                if ($rule['minutes'] !== null) {
                    $this->connection->insert('mfa_policy', [
                        'scope_id' => $scope,
                        'role_id' => Uuid::isValid($scope) ? Uuid::fromHexToBytes($scope) : null,
                        'max_age_minutes' => $rule['minutes'],
                    ]);
                }
            }

            // Do not let an unenrolled administrator lock themselves out.
            if ($this->maxAge($actor) !== null && !$this->connection->fetchOne('SELECT active FROM user_totp WHERE user_id = ?', [Uuid::fromHexToBytes($actor)])) {
                throw ApiException::invalidMfaRule();
            }
            if ($changed) {
                $this->connection->delete('mfa_proof', ['device' => 1]);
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
