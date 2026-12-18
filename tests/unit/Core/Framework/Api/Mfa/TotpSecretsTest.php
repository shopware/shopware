<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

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
    public function testPendingSeedCannotBeUsedAsAnActiveSeed(): void
    {
        $id = Uuid::randomHex();
        $secrets = new TotpSecrets(random_bytes(32));
        $encrypted = $secrets->encrypt($id, active: null, pending: 'seed');
        static::assertSame('seed', $secrets->decrypt($id, $encrypted, pending: true));

        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->decrypt($id, $encrypted, pending: false);
    }

    public function testEncryptedSeedsAreBoundToTheUser(): void
    {
        $secrets = new TotpSecrets(random_bytes(32));
        $encrypted = $secrets->encrypt(Uuid::randomHex(), 'active', 'pending');

        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->decrypt(Uuid::randomHex(), $encrypted, pending: true);
    }

    public function testUnavailableEncryptionPreventsEnrollment(): void
    {
        $secrets = new TotpSecrets('too-short');
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->encrypt(Uuid::randomHex(), active: null, pending: 'seed');
    }

    public function testUnreadableRecordKeepsTheAccountLocked(): void
    {
        $secrets = new TotpSecrets(random_bytes(32));
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->decrypt(Uuid::randomHex(), random_bytes(64), pending: false);
    }
}
