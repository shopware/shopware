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
    public function testRulesListTheConfiguredScopes(): void
    {
        $role = Uuid::randomHex();
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn(['admin' => 1, $role => 1], [$role => 'Support']);
        $policy = new MfaPolicy($connection, new NullLogger());
        static::assertSame([
            ['scope' => 'all', 'name' => '', 'enabled' => false],
            ['scope' => 'admin', 'name' => '', 'enabled' => true],
            ['scope' => $role, 'name' => 'Support', 'enabled' => true],
        ], $policy->rules());
    }

    public function testOnlySubmittedRulesAreUpdated(): void
    {
        $role = Uuid::randomHex();
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$role => 'Support']);
        $connection->method('fetchOne')->willReturn(false);
        $connection->method('transactional')->willReturnCallback(static function (\Closure $callback): void {
            $callback();
        });
        $connection->expects($this->once())->method('delete')->with('mfa_policy', ['scope_id' => 'admin']);
        $connection->expects($this->once())->method('executeStatement')->with(static::anything(), [$role, Uuid::fromHexToBytes($role)]);
        $policy = new MfaPolicy($connection, new NullLogger());
        $policy->save([['scope' => $role, 'enabled' => true], ['scope' => 'admin', 'enabled' => false]], Uuid::randomHex());
    }

    public function testUnenrolledActorCannotRequireTheirOwnEnrollment(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([]);
        $connection->method('fetchOne')->willReturn(1, false);
        $connection->method('transactional')->willReturnCallback(static function (\Closure $callback): void {
            $callback();
        });
        $policy = new MfaPolicy($connection, new NullLogger());
        $this->expectException(ApiException::class);
        $policy->save([['scope' => 'admin', 'enabled' => true]], Uuid::randomHex());
    }

    /**
     * @param array<mixed> $rules
     */
    #[TestWith([[['scope' => 'all', 'enabled' => 1]]])]
    #[TestWith([[['scope' => 'all', 'enabled' => 'false']]])]
    #[TestWith([[['scope' => 'admin']]])]
    #[TestWith([[['scope' => 'unknown', 'enabled' => true]]])]
    #[TestWith([[['scope' => 'all', 'enabled' => true], ['scope' => 'all', 'enabled' => false]]])]
    public function testInvalidRulesCannotChangePolicy(array $rules): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([]);
        $connection->expects($this->never())->method('transactional');
        $policy = new MfaPolicy($connection, new NullLogger());
        $this->expectException(ApiException::class);
        $policy->save($rules, Uuid::randomHex());
    }
}
