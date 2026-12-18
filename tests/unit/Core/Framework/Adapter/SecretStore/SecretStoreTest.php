<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\SecretStore;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SecretStore::class)]
class SecretStoreTest extends TestCase
{
    public function testRotationRewrapsTheSeedWithTheCurrentKeyAndPreservesTheOwner(): void
    {
        $oldKey = random_bytes(32);
        $old = new SecretCipher($oldKey);
        $cipher = SecretCipher::forRotation(random_bytes(32), null, previousAppSecret: $oldKey);
        $original = $old->encrypt('test', 'alice', 'seed');
        $connection = $this->createMock(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $rotate): int => $rotate());
        $connection->method('fetchAllAssociative')->willReturn([[
            'purpose' => 'test',
            'owner_id' => 'alice',
            'key_id' => $old->currentId,
            'ciphertext' => $original,
        ]], []);
        $connection->expects($this->once())->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $parameters) use ($original, $cipher): int {
                static::assertSame(['test', 'alice', $cipher->currentId], \array_slice($parameters, 0, 3));
                static::assertNotSame($original, $parameters[3]);
                static::assertSame('seed', $cipher->decrypt(...$parameters));

                return 1;
            }
        );
        static::assertSame(1, (new SecretStore($connection, $cipher))->rotate());
    }

    public function testMissingValuesAreDistinctFromUnreadableValues(): void
    {
        $cipher = new SecretCipher(random_bytes(32));
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false, [
            'key_id' => $cipher->currentId,
            'ciphertext' => $cipher->encrypt('test', 'alice', 'seed'),
        ]);
        $connection->expects($this->once())->method('delete')->with('secret_store', ['purpose' => 'test', 'owner_id' => 'alice']);
        $store = new SecretStore($connection, $cipher);
        $store->delete('test', 'alice');
        static::assertNull($store->get('test', 'alice'));
        $this->expectException(AdapterException::class);
        $store->get('test', 'bob');
    }

    public function testInvalidOwnerIsRejectedBeforePersistence(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $this->expectException(AdapterException::class);
        $store->put('test', str_repeat('x', 129), 'secret');
    }
}
