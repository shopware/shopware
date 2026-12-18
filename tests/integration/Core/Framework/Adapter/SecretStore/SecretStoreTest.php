<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\SecretStore;

use Doctrine\DBAL\Connection;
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

    public function testRotationPreservesValuesAcrossMultipleBatches(): void
    {
        $database = static::getContainer()->get(Connection::class);
        $first = random_bytes(136);
        $second = base64_encode(random_bytes(32));
        $old = new SecretStore($database, new SecretCipher($first));
        static::assertNull($old->get('test', 'alice'));
        $old->put('test', 'alice', "sensitive\0data");
        $original = $database->fetchOne('SELECT ciphertext FROM secret_store WHERE owner_id = ?', ['alice']);
        static::assertStringNotContainsString('sensitive', $original);
        $old->put('test', 'alice', "sensitive\0data");
        static::assertNotSame($original, $database->fetchOne('SELECT ciphertext FROM secret_store WHERE owner_id = ?', ['alice']));
        for ($i = 1; $i <= 100; ++$i) {
            $old->put('test', (string) $i, 'key-' . $i);
        }

        $store = new SecretStore($database, SecretCipher::createForRotation($second, $first, random_bytes(32)));
        $command = new CommandTester(new RotateSecretsCommand($store));
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        static::assertStringContainsString('101 secrets', $command->getDisplay());
        $current = new SecretStore($database, new SecretCipher($second));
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

        $store = new SecretStore($database, SecretCipher::createForRotation($key, null, $appSecret));
        $command = new CommandTester(new RotateSecretsCommand($store));
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        static::assertStringContainsString('Re-encrypted 1 secret.', $command->getDisplay());

        $current = new SecretStore($database, new SecretCipher($key));
        static::assertSame('seed', $current->get('test', 'alice'));
        static::assertSame(0, $current->rotate());
    }

    public function testConfiguredRotationCommandCanRunWithoutPreviousKeys(): void
    {
        $command = new CommandTester(static::getContainer()->get(RotateSecretsCommand::class));
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        static::assertStringContainsString('Re-encrypted 0 secrets.', $command->getDisplay());
    }
}
