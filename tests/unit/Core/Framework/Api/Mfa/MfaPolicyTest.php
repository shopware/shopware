<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Mfa\MfaPolicy;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MfaPolicy::class)]
class MfaPolicyTest extends TestCase
{
    public function testRulesDistinguishOptionalFromRequiredAtEveryLogin(): void
    {
        $role = Uuid::randomHex();
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn(['admin' => 0, $role => '1440'], [$role => 'Support']);
        $policy = new MfaPolicy($connection, new NullLogger());
        static::assertSame([
            ['scope' => 'all', 'name' => '', 'minutes' => null],
            ['scope' => 'admin', 'name' => '', 'minutes' => 0],
            ['scope' => $role, 'name' => 'Support', 'minutes' => 1440],
        ], $policy->rules());
    }

    public function testOnlyChangedRulesRevokeRememberedBrowsers(): void
    {
        $role = Uuid::randomHex();
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$role => 'Support']);
        $connection->method('fetchOne')->willReturn(false, null, '1440', null);
        $connection->method('transactional')->willReturnCallback(static function (\Closure $callback): void {
            $callback();
        });
        $deletes = [];
        $connection->method('delete')->willReturnCallback(static function (string $table, array $criteria) use (&$deletes): int {
            $deletes[] = [$table, $criteria];

            return 1;
        });
        $connection->expects($this->once())->method('insert')->with('mfa_policy', [
            'scope_id' => $role,
            'role_id' => Uuid::fromHexToBytes($role),
            'max_age_minutes' => 1440,
        ]);
        $policy = new MfaPolicy($connection, new NullLogger());
        $actor = Uuid::randomHex();
        $rules = [['scope' => $role, 'minutes' => 1440]];
        $policy->save($rules, $actor);
        $policy->save($rules, $actor);
        static::assertSame([['mfa_policy', ['scope_id' => $role]], ['mfa_proof', ['device' => 1]]], $deletes);
    }

    public function testUnenrolledActorCannotRequireTheirOwnEnrollment(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([]);
        $connection->method('fetchOne')->willReturn(false, 0, false);
        $connection->method('transactional')->willReturnCallback(static function (\Closure $callback): void {
            $callback();
        });
        $policy = new MfaPolicy($connection, new NullLogger());
        $this->expectException(ApiException::class);
        $policy->save([['scope' => 'admin', 'minutes' => 0]], Uuid::randomHex());
    }

    #[TestWith([-1])]
    #[TestWith([525601])]
    #[TestWith(['0'])]
    public function testInvalidAgeCannotChangePolicy(int|string $minutes): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([]);
        $connection->expects($this->never())->method('transactional');
        $policy = new MfaPolicy($connection, new NullLogger());
        $this->expectException(ApiException::class);
        $policy->save([['scope' => 'all', 'minutes' => $minutes]], Uuid::randomHex());
    }
}
