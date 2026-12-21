<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Plugin\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Command\MakerCommand;
use Shopware\Core\Framework\Plugin\Command\Scaffolding\Generator\EntityGenerator;
use Shopware\Core\Framework\Plugin\Command\Scaffolding\Generator\ScaffoldingGenerator;
use Shopware\Core\Framework\Plugin\Command\Scaffolding\PluginScaffoldConfiguration;
use Shopware\Core\Framework\Plugin\Command\Scaffolding\ScaffoldingCollector;
use Shopware\Core\Framework\Plugin\Command\Scaffolding\ScaffoldingWriter;
use Shopware\Core\Framework\Plugin\Command\Scaffolding\StubCollection;
use Shopware\Core\Framework\Plugin\PluginEntity;
use Shopware\Core\Framework\Plugin\PluginService;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MakerCommand::class)]
class MakerCommandTest extends TestCase
{
    public function testExecute(): void
    {
        $scaffoldingWriter = $this->createMock(ScaffoldingWriter::class);
        $scaffoldingWriter->expects($this->once())
            ->method('write')
            ->with(static::callback(static function (StubCollection $stubCollection): bool {
                $stub = $stubCollection->get('src/Resources/config/services.php');

                return $stub !== null && str_contains($stub->getContent() ?? '', 'Dummy content');
            }), static::callback(static function (PluginScaffoldConfiguration $configuration): bool {
                return $configuration->hasOption('foo') && $configuration->getOption('foo');
            }));

        $pluginService = $this->createMock(PluginService::class);
        $pluginService->expects($this->once())
            ->method('getPluginByName')
            ->with('ExamplePlugin')
            ->willReturn($this->getPluginEntity());

        $generator = new DummyScaffoldingGenerator();
        $otherGenerator = $this->createMock(ScaffoldingGenerator::class);
        $otherGenerator->expects($this->never())->method('generateStubs');

        $command = new MakerCommand($generator, new ScaffoldingCollector([$generator, $otherGenerator]), $scaffoldingWriter, $pluginService);
        $command->setName('make:foo');

        $tester = new CommandTester($command);
        $tester->setInputs(['ExamplePlugin']);
        $res = $tester->execute([]);

        static::assertSame(Command::SUCCESS, $res);
    }

    public function testEntitiesOptionAcceptsCommaSeparatedList(): void
    {
        $scaffoldingWriter = $this->createMock(ScaffoldingWriter::class);
        $scaffoldingWriter->expects($this->once())
            ->method('write')
            ->with(static::anything(), static::callback(static function (PluginScaffoldConfiguration $configuration): bool {
                static::assertSame(['Foo', 'Bar'], $configuration->getOption(EntityGenerator::OPTION_NAME));

                return true;
            }));

        $pluginService = static::createStub(PluginService::class);
        $pluginService->method('getPluginByName')->willReturn($this->getPluginEntity());

        $generator = new EntityGenerator(new MockClock());
        $command = new MakerCommand($generator, new ScaffoldingCollector([$generator]), $scaffoldingWriter, $pluginService);
        $command->setName('make:plugin:entity');

        // StringInput parses like the real CLI; the ArrayInput used by CommandTester accepts values for flag options
        $input = new StringInput('ExamplePlugin --entities=Foo,Bar');
        $input->setInteractive(false);

        static::assertSame(Command::SUCCESS, $command->run($input, new NullOutput()));
    }

    public function testInteractRejectsBlankPluginName(): void
    {
        $generator = new DummyScaffoldingGenerator();
        $command = new MakerCommand($generator, new ScaffoldingCollector([$generator]), static::createStub(ScaffoldingWriter::class), static::createStub(PluginService::class));
        $command->setName('make:foo');

        $tester = new CommandTester($command);
        // First input is blank (rejected by NotBlank validator), second is valid
        $tester->setInputs(['', 'ExamplePlugin']);

        $tester->execute([], ['interactive' => true]);

        static::assertStringContainsString('This value should not be blank', $tester->getDisplay());
    }

    public function testInteractSetsValidPluginNameOnArgument(): void
    {
        $scaffoldingWriter = static::createStub(ScaffoldingWriter::class);

        $pluginService = $this->createMock(PluginService::class);
        $pluginService->expects($this->once())
            ->method('getPluginByName')
            ->with('MyPlugin')
            ->willReturn($this->getPluginEntity());

        $generator = new DummyScaffoldingGenerator();
        $command = new MakerCommand($generator, new ScaffoldingCollector([$generator]), $scaffoldingWriter, $pluginService);
        $command->setName('make:foo');

        $tester = new CommandTester($command);
        $tester->setInputs(['MyPlugin']);

        $res = $tester->execute([]);

        static::assertSame(Command::SUCCESS, $res);
    }

    public function testExecuteWithNoNameErrors(): void
    {
        $scaffoldingWriter = static::createStub(ScaffoldingWriter::class);

        $pluginService = static::createStub(PluginService::class);

        $generator = new DummyScaffoldingGenerator();

        $command = new MakerCommand($generator, new ScaffoldingCollector([$generator]), $scaffoldingWriter, $pluginService);
        $command->setName('make:foo');

        $tester = new CommandTester($command);
        $res = $tester->execute([], ['interactive' => false]);

        static::assertSame(Command::FAILURE, $res);
        static::assertStringContainsString('Plugin name is required', $tester->getDisplay());
    }

    public function testExecuteWithoutPluginPathErrors(): void
    {
        $scaffoldingWriter = static::createStub(ScaffoldingWriter::class);

        $pluginService = $this->createMock(PluginService::class);
        $pluginService->expects($this->once())
            ->method('getPluginByName')
            ->with('ExamplePlugin')
            ->willReturn(new PluginEntity());

        $generator = new DummyScaffoldingGenerator();

        $command = new MakerCommand($generator, new ScaffoldingCollector([$generator]), $scaffoldingWriter, $pluginService);
        $command->setName('make:foo');

        $tester = new CommandTester($command);
        $tester->setInputs(['ExamplePlugin']);
        $res = $tester->execute([]);

        static::assertSame(Command::FAILURE, $res);
        static::assertStringContainsString('Plugin base path is null', $tester->getDisplay());
    }

    private function getPluginEntity(): PluginEntity
    {
        $plugin = new PluginEntity();
        $plugin->setActive(true);
        $plugin->setBaseClass(ExamplePlugin::class);
        $plugin->setPath(__DIR__);

        return $plugin;
    }
}

/**
 * @internal
 */
class ExamplePlugin extends Plugin
{
}

/**
 * @internal
 */
class DummyScaffoldingGenerator implements ScaffoldingGenerator
{
    public function hasCommandOption(): bool
    {
        return true;
    }

    public function getCommandOption(): ?InputOption
    {
        return null;
    }

    public function getCommandOptionName(): string
    {
        return 'plugin-name';
    }

    public function getCommandOptionDescription(): string
    {
        return 'Plugin Name';
    }

    public function getCommandOptionTitle(): string
    {
        return '';
    }

    public function getCommandOptionDescriptionLong(): string
    {
        return '';
    }

    public function addScaffoldConfig(PluginScaffoldConfiguration $config, InputInterface $input, OutputInterface $output): void
    {
        $config->addOption('foo', true);
    }

    public function generateStubs(PluginScaffoldConfiguration $configuration, StubCollection $stubCollection): void
    {
        if (!$configuration->hasOption('foo') || !$configuration->getOption('foo')) {
            return;
        }

        $stubCollection->append('src/Resources/config/services.php', 'Dummy content');
    }
}
