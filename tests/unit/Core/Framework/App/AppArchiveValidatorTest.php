<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppArchiveValidator;
use Shopware\Core\Framework\App\Exception\AppArchiveValidationFailure;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppArchiveValidator::class)]
class AppArchiveValidatorTest extends TestCase
{
    public function testExceptionIsThrownWhenManifestIsMissing(): void
    {
        $archive = $this->openArchive('AppWithoutManifestFile.zip');

        $validator = new AppArchiveValidator();

        $this->expectExceptionObject(AppArchiveValidationFailure::missingManifest());

        $validator->validate($archive, 'TestApp');
    }

    public function testExceptionIsThrownWhenAppNameDoesNotMatch(): void
    {
        $archive = $this->openArchive('App.zip');

        $validator = new AppArchiveValidator();

        $this->expectExceptionObject(AppArchiveValidationFailure::appNameMismatch('WrongName', 'TestApp'));

        $validator->validate($archive, 'WrongName');
    }

    public function testExceptionIsThrownWhenArchiveHasInvalidPrefix(): void
    {
        $archive = $this->openArchive('AppInvalidPrefix.zip');

        $validator = new AppArchiveValidator();

        $this->expectExceptionObject(AppArchiveValidationFailure::invalidPrefix('some-file.txt', 'TestApp'));

        $validator->validate($archive, 'TestApp');
    }

    public function testExceptionIsThrownWhenArchiveHasNoTopLevelFolder(): void
    {
        $archive = $this->openArchive('AppNoTobLevelFolder.zip');

        $validator = new AppArchiveValidator();

        $this->expectExceptionObject(AppArchiveValidationFailure::noTopLevelFolder());

        $validator->validate($archive, 'TestApp');
    }

    public function testExceptionIsThrownWhenAnEntryOfTheArchiveCannotBeRead(): void
    {
        $archive = new class extends \ZipArchive {
            public function statIndex(int $index, int $flags = 0): array|false
            {
                return false;
            }
        };
        $archive->open(__DIR__ . '/_fixtures/FileTraversal.zip', \ZipArchive::RDONLY);
        static::assertGreaterThan(0, $archive->numFiles);

        $this->expectExceptionObject(AppArchiveValidationFailure::appEmpty());

        (new AppArchiveValidator())->validate($archive);
    }

    public function testExceptionIsThrownOnDirectoryTraversal(): void
    {
        $archive = $this->openArchive('FileTraversal.zip');

        $validator = new AppArchiveValidator();

        $this->expectExceptionObject(AppArchiveValidationFailure::directoryTraversal());

        $validator->validate($archive, 'TestApp');
    }

    public function testExceptionIsThrownForSiblingDirectoryWithSharedPrefix(): void
    {
        $archive = $this->createArchiveWithEntries([
            'TestApp/manifest.xml',
            'TestAppSibling/evil.php',
        ]);

        $this->expectExceptionObject(AppArchiveValidationFailure::invalidPrefix('TestAppSibling/evil.php', 'TestApp'));

        (new AppArchiveValidator())->validate($archive, 'TestApp');
    }

    public function testExceptionIsThrownForBackslashEntry(): void
    {
        $archive = $this->createArchiveWithEntries([
            'TestApp/manifest.xml',
            'TestApp\\marker.txt',
        ]);

        $this->expectExceptionObject(AppArchiveValidationFailure::invalidPrefix('TestApp\\marker.txt', 'TestApp'));

        (new AppArchiveValidator())->validate($archive, 'TestApp');
    }

    /**
     * @param list<string> $entries
     */
    #[DataProvider('invalidTopLevelFolderProvider')]
    public function testExceptionIsThrownForInvalidTopLevelFolder(array $entries): void
    {
        $archive = $this->createArchiveWithEntries($entries);

        $this->expectExceptionObject(AppArchiveValidationFailure::noTopLevelFolder());

        (new AppArchiveValidator())->validate($archive);
    }

    /**
     * @return iterable<string, array{entries: list<string>}>
     */
    public static function invalidTopLevelFolderProvider(): iterable
    {
        yield 'dot prefix' => [
            'entries' => [
                './manifest.xml',
                './OtherApp/evil.php',
            ],
        ];
        yield 'dot-dot prefix' => [
            'entries' => [
                '../manifest.xml',
            ],
        ];
        yield 'leading slash' => [
            'entries' => [
                '/manifest.xml',
                '/OtherApp/evil.php',
            ],
        ];
        yield 'backslash in top-level folder' => [
            'entries' => [
                'Evil\\App/manifest.xml',
            ],
        ];
    }

    #[DataProvider('directoryTraversalEntryProvider')]
    public function testExceptionIsThrownForDirectoryTraversalEntry(string $maliciousEntry): void
    {
        $archive = $this->createArchiveWithEntries([
            'TestApp/manifest.xml',
            $maliciousEntry,
        ]);

        $this->expectExceptionObject(AppArchiveValidationFailure::directoryTraversal());

        (new AppArchiveValidator())->validate($archive, 'TestApp');
    }

    /**
     * @return iterable<string, array{maliciousEntry: string}>
     */
    public static function directoryTraversalEntryProvider(): iterable
    {
        yield 'parent traversal segment' => ['maliciousEntry' => 'TestApp/../evil.php'];
        yield 'trailing dot-dot segment' => ['maliciousEntry' => 'TestApp/..'];
        yield 'bare dot-dot entry' => ['maliciousEntry' => '..'];
    }

    #[DoesNotPerformAssertions]
    public function testWithValidArchive(): void
    {
        $archive = $this->openArchive('App.zip');
        $validator = new AppArchiveValidator();

        $validator->validate($archive, 'TestApp');
    }

    #[DoesNotPerformAssertions]
    public function testWithValidArchiveWithoutExpectedName(): void
    {
        $archive = $this->openArchive('App.zip');
        $validator = new AppArchiveValidator();

        $validator->validate($archive);
    }

    private function openArchive(string $fixture): \ZipArchive
    {
        $archive = new \ZipArchive();
        $archive->open(__DIR__ . '/_fixtures/' . $fixture, \ZipArchive::RDONLY);

        return $archive;
    }

    /**
     * @param list<string> $entries
     */
    private function createArchiveWithEntries(array $entries): \ZipArchive
    {
        $fixture = match (\count($entries)) {
            1 => 'AppNoTobLevelFolder.zip',
            2 => 'App.zip',
            3 => 'AppInvalidPrefix.zip',
            default => throw new \InvalidArgumentException('Unsupported entry count: ' . \count($entries)),
        };

        $archive = new class($entries) extends \ZipArchive {
            /**
             * @param list<string> $entries
             */
            public function __construct(private readonly array $entries)
            {
            }

            public function statIndex(int $index, int $flags = 0): array|false
            {
                return isset($this->entries[$index]) ? ['name' => $this->entries[$index]] : false;
            }

            public function statName(string $name, int $flags = 0): array|false
            {
                return \in_array($name, $this->entries, true) ? ['name' => $name] : false;
            }
        };

        $archive->open(__DIR__ . '/_fixtures/' . $fixture, \ZipArchive::RDONLY);
        static::assertSame(\count($entries), $archive->numFiles);

        return $archive;
    }
}
