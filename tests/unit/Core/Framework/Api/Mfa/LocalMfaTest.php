<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Api\Mfa\TotpAuthenticator;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LocalMfa::class)]
class LocalMfaTest extends TestCase
{
    public function testResetWithWeakKeyCannotChangeTheFactorOrRevokeSessions(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactional');
        $secrets = new TotpSecrets($connection, 'too-short');
        $mfa = new LocalMfa($connection, new MockClock(), new TotpAuthenticator(), $secrets, new NullLogger());
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $mfa->reset(Uuid::randomHex(), null);
    }

    public function testStateListingOnlyExposesEnrollmentStatus(): void
    {
        $connection = static::createStub(Connection::class);
        $enabled = Uuid::randomHex();
        $reset = Uuid::randomHex();
        $connection->method('fetchAllAssociative')->willReturn([
            ['user_id' => Uuid::fromHexToBytes($enabled), 'active' => 1],
            ['user_id' => Uuid::fromHexToBytes($reset), 'active' => 0],
        ]);
        $secrets = new TotpSecrets($connection, random_bytes(32));
        $mfa = new LocalMfa($connection, new MockClock(), new TotpAuthenticator(), $secrets, new NullLogger());
        static::assertSame([$enabled => 'enabled', $reset => 'reset'], $mfa->states());
    }
}
