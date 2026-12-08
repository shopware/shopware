<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Command\TestExtensionsCommand;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 *
 * The bridge behaviour this command inherits is covered by
 * AbstractExtensionToolingCommandTest; the entry script is all this subclass owns.
 */
#[Package('framework')]
#[CoversClass(TestExtensionsCommand::class)]
class TestExtensionsCommandTest extends TestCase
{
    public function testTestCommandRunsTheTestEntryScriptWithTheJestOptions(): void
    {
        $command = new class($this->kernel(), __DIR__ . '/_fixtures/administration-root') extends TestExtensionsCommand {
            /**
             * @var list<string>|null
             */
            public ?array $spawned = null;

            protected function runTooling(array $command, string $cwd, array $env, OutputInterface $output): int
            {
                $this->spawned = $command;

                return self::SUCCESS;
            }
        };

        (new CommandTester($command))->execute(['tooling-args' => ['--only=MyPlugin', '--', '--watch']]);

        static::assertNotNull($command->spawned);
        static::assertStringEndsWith('scripts/extensionTooling/test.ts', $command->spawned[2]);
        static::assertContains('--only=MyPlugin', $command->spawned);
        static::assertContains('--watch', $command->spawned);
    }

    private function kernel(): KernelInterface
    {
        $kernel = static::createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/shop');

        return $kernel;
    }
}
