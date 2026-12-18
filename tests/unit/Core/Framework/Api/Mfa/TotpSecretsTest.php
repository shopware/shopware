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
    public function testPendingSeedIsBoundToTheUserAndCannotBeUsedAsAnActiveSeed(): void
    {
        $connection = static::createStub(Connection::class);
        $id = Uuid::randomHex();
        $row = [];
        $connection->method('update')->willReturnCallback(static function (string $table, array $values) use (&$row): int {
            $row = $values;

            return 1;
        });
        $secrets = new TotpSecrets($connection, random_bytes(32));
        $secrets->put($id, 'seed', true);
        $encrypted = $row['legacy_pending'];
        static::assertNotSame('seed', $encrypted);
        static::assertSame('seed', $secrets->get($id, true, $encrypted));
        $secrets->delete($id, true);
        static::assertNull($row['legacy_pending']);
        foreach ([[$id, false], [Uuid::randomHex(), true]] as [$owner, $pending]) {
            try {
                $secrets->get($owner, $pending, $encrypted);
                static::fail('Accepted seed in the wrong context');
            } catch (MfaChallenge $exception) {
                static::assertSame('mfa_unavailable', $exception->getMessage());
            }
        }
    }

    public function testUnavailableEncryptionPreventsEnrollmentBeforeWriting(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');
        $secrets = new TotpSecrets($connection, 'too-short');
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->put(Uuid::randomHex(), 'seed', true);
    }

    public function testUnreadableRecordIsNeverDiscarded(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');
        $secrets = new TotpSecrets($connection, random_bytes(32));
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->get(Uuid::randomHex(), false, random_bytes(64));
    }
}
