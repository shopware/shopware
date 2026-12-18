<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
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
    #[TestWith([false])]
    #[TestWith([true])]
    public function testMissingSecretKeepsTheAccountLocked(bool $pending): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $secrets = new TotpSecrets(static fn (): SecretStore => $store);

        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->get(Uuid::randomHex(), $pending);
    }
}
