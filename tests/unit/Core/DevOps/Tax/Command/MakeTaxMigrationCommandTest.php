<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\BaseDatasetReader;
use Shopware\Core\DevOps\Tax\Command\MakeTaxMigrationCommand;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesDatasetFile;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesMigrationGenerator;
use Shopware\Core\DevOps\Tax\GeneratedMigrationFiles;
use Shopware\Core\DevOps\Tax\MonorepoCheck;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\Framework\Util\InMemoryUtilFilesystem;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(MakeTaxMigrationCommand::class)]
#[CoversClass(BaseDatasetReader::class)]
#[CoversClass(GeneratedMigrationFiles::class)]
#[CoversClass(MonorepoCheck::class)]
#[CoversClass(DefaultTaxRatesDatasetFile::class)]
class MakeTaxMigrationCommandTest extends TestCase
{
    private const PROJECT_DIR = '/project';

    private const COMPOSER_JSON = self::PROJECT_DIR . '/composer.json';

    private const DATASET = self::PROJECT_DIR . '/src/Core/System/Tax/default-tax-rates.json';

    private const MONOREPO = '{"name": "shopware/platform"}';

    private const BASE = '{"DE": {"standard_rate": 19}}';

    public function testAbortsOutsideTheMonorepo(): void
    {
        $filesystem = new InMemoryUtilFilesystem([
            self::COMPOSER_JSON => '{"name": "shopware/production"}',
            self::DATASET => '{"DE": {"standard_rate": 20}}',
        ]);

        $tester = $this->createTester($filesystem, self::BASE);

        static::assertSame(1, $tester->execute([]));
        static::assertStringContainsString('shopware/platform', $tester->getDisplay());
        static::assertCount(2, $filesystem->dumpedFiles());
    }

    public function testAbortsWithoutComposerJson(): void
    {
        $filesystem = new InMemoryUtilFilesystem([self::DATASET => '{"DE": {"standard_rate": 20}}']);

        $tester = $this->createTester($filesystem, self::BASE);

        static::assertSame(1, $tester->execute([]));
    }

    public function testAbortsWhenTheBaseHasNoDataset(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 20}}');

        $tester = $this->createTester($filesystem, null);

        static::assertSame(1, $tester->execute(['--base' => 'nowhere']));
        static::assertStringContainsString('The base "nowhere" has no default tax rates dataset', $tester->getDisplay());
        static::assertCount(2, $filesystem->dumpedFiles());
    }

    public function testNothingToDoWritesNothing(): void
    {
        $filesystem = $this->createProject(self::BASE);

        $tester = $this->createTester($filesystem, self::BASE);

        static::assertSame(0, $tester->execute([]));
        static::assertStringContainsString('No rate change, nothing generated.', $tester->getDisplay());
        static::assertCount(2, $filesystem->dumpedFiles());
    }

    public function testWritesMigrationAndTest(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 20}}');

        $tester = $this->createTester($filesystem, self::BASE);

        static::assertSame(0, $tester->execute([]));

        $migrations = $this->dumpedPaths($filesystem, '#^/project/src/Core/Migration/V6_6/Migration\d+DefaultTaxRates\.php$#');
        $tests = $this->dumpedPaths($filesystem, '#^/project/tests/migration/Core/V6_6/Migration\d+DefaultTaxRatesTest\.php$#');
        static::assertCount(1, $migrations);
        static::assertCount(1, $tests);
        static::assertStringContainsString('\'standard_rate\' => 20,', $filesystem->dumpedFiles()[$migrations[0]]);
        static::assertStringContainsString(substr($migrations[0], \strlen(self::PROJECT_DIR) + 1), $tester->getDisplay());
        static::assertStringContainsString(substr($tests[0], \strlen(self::PROJECT_DIR) + 1), $tester->getDisplay());
    }

    public function testRegenerationReplacesBranchOnlyFilesAndKeepsFilesOfTheBase(): void
    {
        $old = 'src/Core/Migration/V6_6/Migration1700000001DefaultTaxRates.php';
        $oldTest = 'tests/migration/Core/V6_6/Migration1700000001DefaultTaxRatesTest.php';
        $shipped = 'src/Core/Migration/V6_6/Migration1600000000DefaultTaxRates.php';
        $filesystem = $this->createProject('{"DE": {"standard_rate": 20}}');
        foreach ([$old, $oldTest, $shipped] as $path) {
            $filesystem->dumpFile(self::PROJECT_DIR . '/' . $path, 'x');
        }

        $tester = $this->createTester($filesystem, self::BASE, [$old, $oldTest, $shipped], [$shipped]);

        static::assertSame(0, $tester->execute([]));
        static::assertStringContainsString('Removed ' . $old, $tester->getDisplay());
        static::assertStringContainsString('Removed ' . $oldTest, $tester->getDisplay());
        static::assertStringNotContainsString('Removed ' . $shipped, $tester->getDisplay());
        $dumped = $filesystem->dumpedFiles();
        static::assertArrayNotHasKey(self::PROJECT_DIR . '/' . $old, $dumped);
        static::assertArrayNotHasKey(self::PROJECT_DIR . '/' . $oldTest, $dumped);
        static::assertArrayHasKey(self::PROJECT_DIR . '/' . $shipped, $dumped);
        static::assertCount(2, $this->dumpedPaths($filesystem, '#/Migration\d+DefaultTaxRates\.php$#'));
    }

    public function testRevertedDatasetRemovesBranchOnlyFiles(): void
    {
        $old = 'src/Core/Migration/V6_6/Migration1700000001DefaultTaxRates.php';
        $filesystem = $this->createProject(self::BASE);
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $old, 'x');

        $tester = $this->createTester($filesystem, self::BASE, [$old], []);

        static::assertSame(0, $tester->execute([]));
        static::assertStringContainsString('Removed ' . $old, $tester->getDisplay());
        static::assertStringContainsString('No rate change, nothing generated.', $tester->getDisplay());
        static::assertArrayNotHasKey(self::PROJECT_DIR . '/' . $old, $filesystem->dumpedFiles());
    }

    public function testUnchangedBranchFilesKeepTheirTimestamp(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 20}}');
        $generated = (new DefaultTaxRatesMigrationGenerator())->generate(['DE' => ['standard_rate' => 20]], ['DE' => ['standard_rate' => 19]], 1700000001);
        static::assertNotNull($generated);
        $migration = 'src/Core/Migration/V6_6/Migration1700000001DefaultTaxRates.php';
        $test = 'tests/migration/Core/V6_6/Migration1700000001DefaultTaxRatesTest.php';
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $migration, $generated->migration);
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $test, $generated->test);
        $before = $filesystem->dumpedFiles();

        $tester = $this->createTester($filesystem, self::BASE, [$migration, $test], []);

        static::assertSame(0, $tester->execute([]));
        static::assertStringContainsString('Unchanged ' . $migration, $tester->getDisplay());
        static::assertStringContainsString('Unchanged ' . $test, $tester->getDisplay());
        static::assertStringNotContainsString('Removed', $tester->getDisplay());
        static::assertSame($before, $filesystem->dumpedFiles());
    }

    public function testChangedRatesRegenerateWithANewTimestamp(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 21}}');
        $generated = (new DefaultTaxRatesMigrationGenerator())->generate(['DE' => ['standard_rate' => 20]], ['DE' => ['standard_rate' => 19]], 1700000001);
        static::assertNotNull($generated);
        $migration = 'src/Core/Migration/V6_6/Migration1700000001DefaultTaxRates.php';
        $test = 'tests/migration/Core/V6_6/Migration1700000001DefaultTaxRatesTest.php';
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $migration, $generated->migration);
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $test, $generated->test);

        $tester = $this->createTester($filesystem, self::BASE, [$migration, $test], []);

        static::assertSame(0, $tester->execute([]));
        static::assertStringContainsString('Removed ' . $migration, $tester->getDisplay());
        static::assertStringNotContainsString('Unchanged', $tester->getDisplay());
        static::assertArrayNotHasKey(self::PROJECT_DIR . '/' . $migration, $filesystem->dumpedFiles());
        $new = $this->dumpedPaths($filesystem, '#/Migration\d+DefaultTaxRates\.php$#');
        static::assertCount(1, $new);
        static::assertStringContainsString('\'standard_rate\' => 21,', $filesystem->dumpedFiles()[$new[0]]);
    }

    public function testStaleBranchFilesAreRemovedNextToAMatchingMigration(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 20}}');
        $generated = (new DefaultTaxRatesMigrationGenerator())->generate(['DE' => ['standard_rate' => 20]], ['DE' => ['standard_rate' => 19]], 1700000001);
        static::assertNotNull($generated);
        $migration = 'src/Core/Migration/V6_6/Migration1700000001DefaultTaxRates.php';
        $test = 'tests/migration/Core/V6_6/Migration1700000001DefaultTaxRatesTest.php';
        $staleMigration = 'src/Core/Migration/V6_6/Migration1700000002DefaultTaxRates.php';
        $staleTest = 'tests/migration/Core/V6_6/Migration1700000002DefaultTaxRatesTest.php';
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $migration, $generated->migration);
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $test, $generated->test);
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $staleMigration, 'x');
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $staleTest, 'x');

        $tester = $this->createTester($filesystem, self::BASE, [$staleMigration, $staleTest, $migration, $test], []);

        static::assertSame(0, $tester->execute([]));
        static::assertStringContainsString('Removed ' . $staleMigration, $tester->getDisplay());
        static::assertStringContainsString('Removed ' . $staleTest, $tester->getDisplay());
        static::assertStringContainsString('Unchanged ' . $migration, $tester->getDisplay());
        static::assertStringContainsString('Unchanged ' . $test, $tester->getDisplay());
        $dumped = $filesystem->dumpedFiles();
        static::assertArrayNotHasKey(self::PROJECT_DIR . '/' . $staleMigration, $dumped);
        static::assertArrayNotHasKey(self::PROJECT_DIR . '/' . $staleTest, $dumped);
        static::assertSame($generated->migration, $dumped[self::PROJECT_DIR . '/' . $migration]);
        static::assertSame($generated->test, $dumped[self::PROJECT_DIR . '/' . $test]);
    }

    public function testMatchingMigrationWithADifferingTestIsRegenerated(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 20}}');
        $generated = (new DefaultTaxRatesMigrationGenerator())->generate(['DE' => ['standard_rate' => 20]], ['DE' => ['standard_rate' => 19]], 1700000001);
        static::assertNotNull($generated);
        $migration = 'src/Core/Migration/V6_6/Migration1700000001DefaultTaxRates.php';
        $test = 'tests/migration/Core/V6_6/Migration1700000001DefaultTaxRatesTest.php';
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $migration, $generated->migration);
        $filesystem->dumpFile(self::PROJECT_DIR . '/' . $test, 'edited by hand');

        $tester = $this->createTester($filesystem, self::BASE, [$migration, $test], []);

        static::assertSame(0, $tester->execute([]));
        static::assertStringContainsString('Removed ' . $migration, $tester->getDisplay());
        static::assertStringContainsString('Removed ' . $test, $tester->getDisplay());
        static::assertStringNotContainsString('Unchanged', $tester->getDisplay());
        $dumped = $filesystem->dumpedFiles();
        static::assertArrayNotHasKey(self::PROJECT_DIR . '/' . $migration, $dumped);
        static::assertArrayNotHasKey(self::PROJECT_DIR . '/' . $test, $dumped);
        $newTests = $this->dumpedPaths($filesystem, '#/Migration\d+DefaultTaxRatesTest\.php$#');
        static::assertCount(1, $newTests);
        static::assertStringNotContainsString('edited by hand', $dumped[$newTests[0]]);
    }

    public function testGeneratedFilesMatchOnlyTheGeneratedNames(): void
    {
        static::assertTrue(GeneratedMigrationFiles::isGenerated('src/Core/Migration/V6_6/Migration1700000001DefaultTaxRates.php'));
        static::assertTrue(GeneratedMigrationFiles::isGenerated('tests/migration/Core/V6_6/Migration1700000001DefaultTaxRatesTest.php'));
        static::assertFalse(GeneratedMigrationFiles::isGenerated('src/Core/Migration/V6_6/Migration1700000001UpdateDefaultTaxRules.php'));
        static::assertFalse(GeneratedMigrationFiles::isGenerated('src/Core/Migration/V6_6/Migration1700000001DefaultTaxRatesTest.php'));
    }

    public function testInvalidWorkingDatasetFails(): void
    {
        $tester = $this->createTester($this->createProject('{"DE": {"reduced_rate": 7}}'), self::BASE);

        $this->expectExceptionObject(TaxException::datasetInvalid('The entry "DE" has no "standard_rate".'));

        $tester->execute([]);
    }

    public function testNoJsonWorkingDatasetFails(): void
    {
        $tester = $this->createTester($this->createProject('not json'), self::BASE);

        $this->expectException(TaxException::class);

        $tester->execute([]);
    }

    public function testMissingWorkingDatasetFails(): void
    {
        $tester = $this->createTester(new InMemoryUtilFilesystem([self::COMPOSER_JSON => self::MONOREPO]), self::BASE);

        $this->expectExceptionObject(TaxException::datasetNotFound(DefaultTaxRatesMigrationGenerator::DATASET_PATH));

        $tester->execute([]);
    }

    public function testReaderRejectsRefsLookingLikeOptions(): void
    {
        $reader = new BaseDatasetReader();

        $this->expectExceptionObject(TaxException::baseUnreadable('--output=/tmp/x', 'not a valid ref.'));

        $reader->read(self::PROJECT_DIR, '--output=/tmp/x');
    }

    private function createProject(string $workingDataset): InMemoryUtilFilesystem
    {
        return new InMemoryUtilFilesystem([
            self::COMPOSER_JSON => self::MONOREPO,
            self::DATASET => $workingDataset,
        ]);
    }

    /**
     * @return list<string>
     */
    private function dumpedPaths(InMemoryUtilFilesystem $filesystem, string $pattern): array
    {
        return array_values(array_filter(
            array_keys($filesystem->dumpedFiles()),
            static fn (string $path): bool => preg_match($pattern, $path) === 1
        ));
    }

    /**
     * @param list<string> $workingFiles
     * @param list<string> $baseFiles
     */
    private function createTester(InMemoryUtilFilesystem $filesystem, ?string $baseDataset, array $workingFiles = [], array $baseFiles = []): CommandTester
    {
        $reader = static::createStub(BaseDatasetReader::class);
        $reader->method('read')->willReturn($baseDataset);
        $reader->method('listGeneratedFiles')->willReturn($baseFiles);
        $generatedFiles = static::createStub(GeneratedMigrationFiles::class);
        $generatedFiles->method('inWorkingTree')->willReturn($workingFiles);

        return new CommandTester(new MakeTaxMigrationCommand(
            self::PROJECT_DIR,
            $reader,
            $generatedFiles,
            new DefaultTaxRatesMigrationGenerator(),
            $filesystem,
            new MonorepoCheck(self::PROJECT_DIR, $filesystem),
            new DefaultTaxRatesDatasetFile(self::PROJECT_DIR, $filesystem),
        ));
    }
}
