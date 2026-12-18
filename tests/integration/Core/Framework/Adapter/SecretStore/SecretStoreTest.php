<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\SecretStore;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\RotateSecretsCommand;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
class SecretStoreTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testIdentifiersAreCaseSensitiveAndSupportTheFullLength(): void
    {
        $store = new SecretStore(static::getContainer()->get(Connection::class), new SecretCipher(random_bytes(32)));
        $purpose = 'app.totp-1';
        $owner = 'User:admin_1';
        $limit = str_repeat('x', 128);
        $store->put($purpose, $owner, 'original');
        $store->put(strtoupper($purpose), $owner, 'other-purpose');
        $store->put($purpose, strtolower($owner), 'other-owner');
        $store->put($limit, $limit, 'max-length');

        static::assertSame('original', $store->get($purpose, $owner));
        static::assertSame('other-purpose', $store->get(strtoupper($purpose), $owner));
        static::assertSame('other-owner', $store->get($purpose, strtolower($owner)));
        static::assertSame('max-length', $store->get($limit, $limit));
    }

    public function testRotationPreservesValuesAndAllowsRetiringBothOldKeys(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $fallback = random_bytes(40);
        $first = base64_encode(random_bytes(32));
        $second = base64_encode(random_bytes(32));
        $old = new SecretStore($database, new SecretCipher($fallback));
        static::assertNull($old->get('test', 'alice'));
        $old->put('test', 'alice', "sensitive\0data");
        $original = $database->fetchOne('SELECT ciphertext FROM secret_store WHERE owner_id = ?', ['alice']);
        static::assertStringNotContainsString('sensitive', $original);
        $old->put('test', 'alice', "sensitive\0data");
        static::assertNotSame($original, $database->fetchOne('SELECT ciphertext FROM secret_store WHERE owner_id = ?', ['alice']));
        $other = new SecretStore($database, new SecretCipher($fallback, $first));
        for ($i = 1; $i <= 100; ++$i) {
            $other->put('test', (string) $i, 'key-' . $i);
        }

        $store = new SecretStore($database, SecretCipher::forRotation('', $second, $first, $fallback));
        $command = new CommandTester(new RotateSecretsCommand($store));
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        static::assertStringContainsString('101 secrets', $command->getDisplay());
        $current = new SecretStore($database, new SecretCipher('', $second));
        static::assertSame(0, $current->rotate());
        static::assertSame("sensitive\0data", $current->get('test', 'alice'));
        static::assertSame('key-100', $current->get('test', '100'));
        $current->delete('test', 'alice');
        static::assertNull($current->get('test', 'alice'));
    }

    public function testFirstDedicatedKeyRequiresNoPreviousKeyConfiguration(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $appSecret = random_bytes(40);
        $key = base64_encode(random_bytes(32));
        $old = new SecretStore($database, new SecretCipher($appSecret));
        $old->put('test', 'alice', 'seed');

        $store = new SecretStore($database, SecretCipher::forRotation($appSecret, $key));
        $command = new CommandTester(new RotateSecretsCommand($store));
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        static::assertStringContainsString('Re-encrypted 1 secret.', $command->getDisplay());

        $current = new SecretStore($database, new SecretCipher('', $key));
        static::assertSame('seed', $current->get('test', 'alice'));
        static::assertSame(0, $current->rotate());
    }

    public function testTransactionReadsCurrentSecretAfterConcurrentReplacement(): void
    {
        $params = static::getContainer()->get(Connection::class)->getParams();
        $database = DriverManager::getConnection($params);
        $writer = DriverManager::getConnection($params);
        $cipher = new SecretCipher(random_bytes(32));
        $owner = bin2hex(random_bytes(16));
        $store = new SecretStore($writer, $cipher);
        try {
            $store->put('test', $owner, 'original');
            $database->beginTransaction();
            $database->fetchOne('SELECT ciphertext FROM secret_store WHERE owner_id = ?', [$owner]);
            $store->put('test', $owner, 'replacement');
            $reader = new SecretStore($database, $cipher);
            try {
                $value = $reader->get('test', $owner);
            } catch (DeadlockException $exception) {
                // MariaDB with snapshot isolation rejects a conflicting locking read instead.
                static::assertSame(1020, $exception->getCode());
                $database->rollBack();
                $value = $reader->get('test', $owner);
            }
            static::assertSame('replacement', $value);
        } finally {
            $database->close();
            $store->delete('test', $owner);
            $writer->close();
        }
    }

    public function testConfiguredRotationCommandCanRunWithoutPreviousKeys(): void
    {
        $command = new CommandTester(static::getContainer()->get(RotateSecretsCommand::class));
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        static::assertStringContainsString('Re-encrypted 0 secrets.', $command->getDisplay());
    }
}
