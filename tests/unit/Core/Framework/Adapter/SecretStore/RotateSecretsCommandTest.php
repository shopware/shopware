<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\SecretStore;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\LegacySecretImporter;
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
    public function testRotationImportsLegacySecretsEvenWhenTheStoreIsEmpty(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('transactional')->willReturnCallback(static fn (\Closure $rotate) => $rotate());
        $connection->expects($this->once())->method('fetchAllAssociative')->willReturn([]);
        $importer = $this->createMock(LegacySecretImporter::class);
        $importer->expects($this->once())->method('importLegacySecrets')->willReturn(1);
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $command = new CommandTester(new RotateSecretsCommand($store, [$importer]));
        static::assertSame(0, $command->execute([]));
        static::assertStringContainsString('Re-encrypted 0 secrets.', $command->getDisplay());
        static::assertStringContainsString('Imported 1 legacy secret.', $command->getDisplay());
    }
}
