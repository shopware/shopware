<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\SecretStore;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\SecretStore\RotateSecretsCommand;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
class SecretStoreTest extends TestCase
{
    use IntegrationTestBehaviour;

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

        $store = new SecretStore($database, new SecretCipher('', $second, $first, $fallback));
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

    public function testRejectsWrongContextKeyAndTampering(): void
    {
        $cipher = new SecretCipher(random_bytes(32));
        $value = $cipher->encrypt('test', 'alice', 'value');
        $id = $cipher->currentId;
        foreach ([
            ['other', 'alice', $id, $value],
            ['test', 'bob', $id, $value],
            ['test', 'alice', random_bytes(32), $value],
            ['test', 'alice', $id, "\x02" . substr($value, 1)],
            ['test', 'alice', $id, substr($value, 0, -1)],
            ['test', 'alice', $id, ''],
        ] as $arguments) {
            try {
                $cipher->decrypt(...$arguments);
                static::fail('Unauthenticated secret accepted');
            } catch (AdapterException $exception) {
                static::assertStringNotContainsString('value', $exception->getMessage());
            }
        }
    }

    public function testInvalidKeyDoesNotFallBack(): void
    {
        $this->expectException(AdapterException::class);
        new SecretCipher(random_bytes(32), 'invalid');
    }
}
