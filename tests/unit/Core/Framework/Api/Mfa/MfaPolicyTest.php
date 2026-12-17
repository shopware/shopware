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
