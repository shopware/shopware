<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Maintenance\User\Service;

use Doctrine\DBAL\Connection;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Maintenance\MaintenanceException;
use Shopware\Core\Maintenance\User\Service\UserProvisioner;

/**
 * @internal
 */
#[Package('framework')]
class UserProvisionerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    #[TestDox('rejects an existing username on a connection with unbuffered queries')]
    public function testProvisionRejectsExistingUsernameWithUnbufferedQueries(): void
    {
        $provisioner = static::getContainer()->get(UserProvisioner::class);
        $provisioner->provision('existing-user', 'shopware-password', ['email' => 'existing-user@example.com']);

        $pdo = static::getContainer()->get(Connection::class)->getNativeConnection();
        static::assertInstanceOf(\PDO::class, $pdo);

        // pdo_mysql reports a row count of 0 for a SELECT while results are not buffered
        $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);

        try {
            $provisioner->provision('existing-user', 'shopware-password', ['email' => 'another-user@example.com']);
            static::fail('Provisioning an existing username must be rejected.');
        } catch (MaintenanceException $exception) {
            static::assertEquals(MaintenanceException::userAlreadyExists('existing-user'), $exception);
        } finally {
            $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
        }
    }
}
