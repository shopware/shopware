<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Mfa\TotpUpdateGuard;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Update\Event\UpdatePrePrepareEvent;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TotpUpdateGuard::class)]
class TotpUpdateGuardTest extends TestCase
{
    #[TestWith(['6.6.10.35', true, true])]
    #[TestWith(['6.7.0.0', false, true])]
    #[TestWith(['v6.7.17.1', true, false])]
    #[TestWith(['6.7.18.0-rc1', true, false])]
    #[TestWith(['6.7.18.0', true, true])]
    public function testUpgradeBoundary(string $target, bool $protected, bool $allowed): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($protected);
        $guard = new TotpUpdateGuard($connection);
        if (!$allowed) {
            $this->expectException(ApiException::class);
        }
        $guard->onPrepare(new UpdatePrePrepareEvent(Context::createCLIContext(), '6.6.10.34', $target));
        static::assertTrue($allowed);
    }
}
