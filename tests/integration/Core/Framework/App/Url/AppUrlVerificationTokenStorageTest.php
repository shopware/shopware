<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App\Url;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Url\AppUrlVerificationTokenStorage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class AppUrlVerificationTokenStorageTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private Connection $connection;

    private AppUrlVerificationTokenStorage $storage;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->storage = new AppUrlVerificationTokenStorage($this->connection);
    }

    public function testATokenCanBeReadUntilItIsDeleted(): void
    {
        $this->storage->save('run-id', 'token');

        static::assertSame('token', $this->storage->get('run-id'));

        $this->storage->delete('run-id');

        static::assertNull($this->storage->get('run-id'));
    }

    public function testATokenOlderThanTwoMinutesIsIgnoredAndRemovedByTheNextSave(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO system_config (id, configuration_key, configuration_value, created_at)
            VALUES (:id, :key, :value, UTC_TIMESTAMP(3) - INTERVAL 3 MINUTE)',
            ['id' => Uuid::randomBytes(), 'key' => 'core.appUrlVerification.leftover', 'value' => '{"_value": "token"}']
        );

        static::assertNull($this->storage->get('leftover'));

        $this->storage->save('run-id', 'token');

        static::assertFalse($this->connection->fetchOne('SELECT 1 FROM system_config WHERE configuration_key = :key', ['key' => 'core.appUrlVerification.leftover']));
    }
}
