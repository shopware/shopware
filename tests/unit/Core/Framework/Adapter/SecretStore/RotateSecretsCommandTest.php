<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\SecretStore;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\RotateSecretsCommand;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RotateSecretsCommand::class)]
class RotateSecretsCommandTest extends TestCase
{
    public function testEmptyStoreIsSafeToRotate(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('transactional')->willReturnCallback(static fn (\Closure $rotate) => $rotate());
        $connection->expects($this->once())->method('fetchAllAssociative')->willReturn([]);
        $command = new CommandTester(new RotateSecretsCommand(new SecretStore($connection, new SecretCipher(random_bytes(32)))));
        static::assertSame(0, $command->execute([]));
        static::assertStringContainsString('Re-encrypted 0 secrets.', $command->getDisplay());
    }
}
