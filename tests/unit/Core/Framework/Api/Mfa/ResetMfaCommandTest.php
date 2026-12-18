<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\ResetMfaCommand;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ResetMfaCommand::class)]
class ResetMfaCommandTest extends TestCase
{
    public function testConfirmedResetIssuesTicketForTheSelectedUser(): void
    {
        $connection = static::createStub(Connection::class);
        $id = random_bytes(16);
        $connection->method('fetchOne')->willReturn($id);
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->once())->method('reset')->with(bin2hex($id), null)->willReturn('one-time-ticket');
        $command = new CommandTester(new ResetMfaCommand($connection, $mfa));
        $command->setInputs(['yes']);
        static::assertSame(0, $command->execute(['username' => 'admin']));
        static::assertStringContainsString('one-time-ticket', $command->getDisplay());
    }

    public function testAbortedResetLeavesFactorIntact(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(random_bytes(16));
        $mfa = $this->createMock(LocalMfa::class);
        $mfa->expects($this->never())->method('reset');
        $command = new CommandTester(new ResetMfaCommand($connection, $mfa));
        $command->setInputs(['no']);
        static::assertSame(1, $command->execute(['username' => 'admin']));
    }
}
