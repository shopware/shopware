<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\SecretStore;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $cipher = new SecretCipher(random_bytes(32), $oldKey);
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

    public function testReadUsesAPlainSelectRegardlessOfTransactionState(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('isTransactionActive');
        $connection->expects($this->once())->method('fetchAssociative')
            ->with(static::logicalNot(static::stringContains('FOR UPDATE')), ['test', 'alice'])
            ->willReturn(false);
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        static::assertNull($store->get('test', 'alice'));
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

    #[DataProvider('invalidIdentifiers')]
    public function testInvalidIdentifiersAreRejectedBeforePersistence(string $purpose, string $owner): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $this->expectExceptionObject(AdapterException::invalidSecretIdentifier());
        $store->put($purpose, $owner, 'secret');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidIdentifiers(): iterable
    {
        yield 'empty purpose' => ['', 'alice'];
        yield 'empty owner' => ['test', ''];
        yield 'oversized purpose' => [str_repeat('x', 129), 'alice'];
        yield 'oversized owner' => ['test', str_repeat('x', 129)];
        yield 'non-ASCII purpose' => ['tést', 'alice'];
        yield 'non-ASCII owner' => ['test', 'älice'];
        yield 'trailing space' => ['test', 'alice '];
        yield 'embedded NUL' => ["test\0value", 'alice'];
        yield 'trailing newline' => ['test', "alice\n"];
        yield 'invalid byte' => ["\xff", 'alice'];
        yield 'punctuation outside the allowlist' => ['test', 'alice/bob'];
    }

    public function testReadRejectsWhitespaceBeforeQuerying(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAssociative');
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $this->expectExceptionObject(AdapterException::invalidSecretIdentifier());
        $store->get('test', "a\tb");
    }

    public function testDeleteRejectsNonAsciiPurposeBeforeQuerying(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('delete');
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $this->expectExceptionObject(AdapterException::invalidSecretIdentifier());
        $store->delete('tést', 'alice');
    }
}
