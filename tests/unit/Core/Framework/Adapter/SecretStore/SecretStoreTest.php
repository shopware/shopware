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
    public function testInvalidOwnerIsRejectedBeforePersistence(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $this->expectException(AdapterException::class);
        $store->put('test', str_repeat('x', 129), 'secret');
    }
}
