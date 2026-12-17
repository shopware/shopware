<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TotpSecrets::class)]
class TotpSecretsTest extends TestCase
{
    public function testUnreadableLegacyRecordIsNeverDiscarded(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');
        $secrets = new TotpSecrets($connection, static fn (): never => throw new \LogicException(), random_bytes(32), null);
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->get(Uuid::randomHex(), false, random_bytes(64));
    }
}
