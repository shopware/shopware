<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\Framework\DataAbstractionLayer\Command;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Command\CreateHydratorCommand;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
class CreateHydratorCommandTest extends TestCase
{
    use KernelTestBehaviour;

    public function testGeneratedHydratorsAreUpToDate(): void
    {
        $tester = new CommandTester(static::getContainer()->get(CreateHydratorCommand::class));

        $status = $tester->execute(['--dry-run' => true]);

        static::assertSame(0, $status, $tester->getDisplay());
    }
}
