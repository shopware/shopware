<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaPolicy;
use Shopware\Core\Framework\Api\Mfa\MfaProof;
use Shopware\Core\Framework\Api\Mfa\TotpAuthenticator;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LocalMfa::class)]
class LocalMfaTest extends TestCase
{
    public function testStateListingOnlyExposesEnrollmentStatus(): void
    {
        $connection = static::createStub(Connection::class);
        $enabled = Uuid::randomHex();
        $reset = Uuid::randomHex();
        $connection->method('fetchAllAssociative')->willReturn([
            ['user_id' => Uuid::fromHexToBytes($enabled), 'active' => 1],
            ['user_id' => Uuid::fromHexToBytes($reset), 'active' => 0],
        ]);
        $secrets = new TotpSecrets($connection, static fn (): never => throw new \LogicException(), random_bytes(32), null);
        $clock = new MockClock();
        $logger = new NullLogger();
        $policy = new MfaPolicy($connection, $logger);
        $proof = new MfaProof($connection, new RequestStack(), $clock);
        $mfa = new LocalMfa($connection, $clock, new TotpAuthenticator(), $secrets, $logger, $policy, $proof);
        static::assertSame([$enabled => 'enabled', $reset => 'reset'], $mfa->states());
    }
}
