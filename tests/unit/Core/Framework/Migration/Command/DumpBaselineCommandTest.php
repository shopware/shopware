<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\BaselineDumper;
use Shopware\Core\Framework\Migration\Command\DumpBaselineCommand;
use Shopware\Core\Framework\Migration\MigrationException;
use Shopware\Core\Test\Stub\Framework\Util\InMemoryUtilFilesystem;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DumpBaselineCommand::class)]
class DumpBaselineCommandTest extends TestCase
{
    private const PROJECT_DIR = '/project';

    private InMemoryUtilFilesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new InMemoryUtilFilesystem();
        $this->filesystem->mkdir(self::PROJECT_DIR . '/src/Core/Migration');
    }

    public function testWritesSchemaAndManifestOfEveryBundle(): void
    {
        $tester = new CommandTester(new DumpBaselineCommand($this->createDumper(), self::PROJECT_DIR, $this->filesystem));

        static::assertSame(Command::SUCCESS, $tester->execute(['--major' => '8']));

        static::assertSame([
            '/project/src/Core/Migration/Baseline/V6_8/schema.sql' => 'CREATE TABLE `Core` (`id` INT);',
            '/project/src/Core/Migration/Baseline/V6_8/migrations.php' => '<?php return [\'Core\' => 1];',
            '/project/src/Storefront/Migration/Baseline/V6_8/schema.sql' => 'CREATE TABLE `Storefront` (`id` INT);',
            '/project/src/Storefront/Migration/Baseline/V6_8/migrations.php' => '<?php return [\'Storefront\' => 1];',
        ], $this->filesystem->dumpedFiles(), 'The seeders are written by hand, the command must not create or overwrite them');

        $display = $tester->getDisplay();
        static::assertMatchesRegularExpression('#Core\s+1\s+1\s+src/Core/Migration/Baseline/V6_8/#', $display);
        static::assertMatchesRegularExpression('#Storefront\s+1\s+1\s+src/Storefront/Migration/Baseline/V6_8/#', $display);
        static::assertStringNotContainsString('Wrote the content', $display);
    }

    public function testWritesDataSnapshot(): void
    {
        $tester = new CommandTester(new DumpBaselineCommand($this->createDumper(), self::PROJECT_DIR, $this->filesystem));

        static::assertSame(Command::SUCCESS, $tester->execute(['--major' => '8', '--data-dir' => '/snapshot']));

        static::assertStringContainsString('Wrote the content of 2 tables to /snapshot', $tester->getDisplay());

        $files = $this->filesystem->dumpedFiles();
        static::assertSame(
            <<<'JSON'
            [
                {
                    "id": "0x01",
                    "name": "Standard rate/ä",
                    "custom_fields": {}
                }
            ]

            JSON,
            $files['/snapshot/tax.json']
        );
        static::assertArrayHasKey('/snapshot/currency.json', $files);
    }

    public function testMajorVersionIsRequired(): void
    {
        $tester = new CommandTester(new DumpBaselineCommand($this->createDumper(), self::PROJECT_DIR, $this->filesystem));

        $this->expectExceptionObject(MigrationException::invalidArgument('The option --major is required and has to be the number of a major version, e.g. "8" for 6.8.'));

        $tester->execute([]);
    }

    public function testBaselineCanOnlyBeDumpedInThePlatformRepository(): void
    {
        $dumper = $this->createMock(BaselineDumper::class);
        $dumper->expects($this->never())->method('assertDumpable');
        $dumper->expects($this->never())->method('dumpSchema');

        // a project that installed the bundles with Composer has them in its vendor directory
        $tester = new CommandTester(new DumpBaselineCommand($dumper, '/shop', $this->filesystem));

        $this->expectExceptionObject(MigrationException::baselineDumpFailed('The baseline can only be dumped in the repository of the Shopware platform.'));

        $tester->execute(['--major' => '8']);
    }

    public function testNothingIsWrittenIfTheDatabaseIsNotDumpable(): void
    {
        $dumper = $this->createMock(BaselineDumper::class);
        $dumper->expects($this->once())->method('assertDumpable')->willThrowException(MigrationException::baselineDumpFailed('not dumpable'));
        $dumper->expects($this->never())->method('dumpSchema');
        $dumper->expects($this->never())->method('dumpManifest');

        $tester = new CommandTester(new DumpBaselineCommand($dumper, self::PROJECT_DIR, $this->filesystem));

        $this->expectExceptionObject(MigrationException::baselineDumpFailed('not dumpable'));

        $tester->execute(['--major' => '8']);
    }

    private function createDumper(): BaselineDumper&Stub
    {
        $dumper = static::createStub(BaselineDumper::class);
        $dumper->method('getBundles')->willReturn(['Core', 'Storefront']);
        $dumper->method('dumpSchema')->willReturnCallback(static fn (string $bundle): string => 'CREATE TABLE `' . $bundle . '` (`id` INT);');
        $dumper->method('dumpManifest')->willReturnCallback(static fn (string $bundle): string => '<?php return [\'' . $bundle . '\' => 1];');
        $dumper->method('dumpData')->willReturnCallback(static function (): \Generator {
            yield 'tax' => [['id' => '0x01', 'name' => 'Standard rate/ä', 'custom_fields' => new \stdClass()]];
            yield 'currency' => [['id' => '0x02']];
        });

        return $dumper;
    }
}
