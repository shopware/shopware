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

    #[DataProvider('invalidPrefixEntryProvider')]
    public function testExceptionIsThrownForInvalidPrefixEntry(string $invalidEntry): void
    {
        $archive = $this->createArchiveWithEntries([
            'TestApp/manifest.xml',
            $invalidEntry,
        ]);

        $this->expectExceptionObject(AppArchiveValidationFailure::invalidPrefix($invalidEntry, 'TestApp'));

        (new AppArchiveValidator())->validate($archive, 'TestApp');
    }

    /**
     * @return iterable<string, array{invalidEntry: string}>
     */
    public static function invalidPrefixEntryProvider(): iterable
    {
        yield 'sibling directory with shared prefix' => ['invalidEntry' => 'TestAppSibling/evil.php'];
        yield 'backslash entry' => ['invalidEntry' => 'TestApp\\marker.txt'];
        yield 'backslash traversal' => ['invalidEntry' => 'TestApp\\..\\evil.php'];
        yield 'backslash traversal inside app folder' => ['invalidEntry' => 'TestApp/..\\..\\evil.php'];
        yield 'absolute path entry' => ['invalidEntry' => '/etc/passwd'];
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
        yield 'directory name ending with double dots' => ['maliciousEntry' => 'TestApp/foo../OtherApp/evil.php'];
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

    /**
     * @param list<string> $entries
     */
    #[DataProvider('validArchiveEntriesProvider')]
    public function testWithValidArchiveLayouts(array $entries): void
    {
        $archive = $this->createArchiveWithEntries($entries);

        (new AppArchiveValidator())->validate($archive, 'TestApp');
    }

    /**
     * @return iterable<string, array{entries: list<string>}>
     */
    public static function validArchiveEntriesProvider(): iterable
    {
        yield 'top-level directory entry first' => [
            'entries' => ['TestApp/', 'TestApp/manifest.xml'],
        ];
        yield 'bare prefix entry without trailing slash' => [
            'entries' => ['TestApp/manifest.xml', 'TestApp'],
        ];
        yield 'nested files' => [
            'entries' => ['TestApp/manifest.xml', 'TestApp/Resources/app/x.js'],
        ];
        yield 'double dots inside file name' => [
            'entries' => ['TestApp/manifest.xml', 'TestApp/foo..bar'],
        ];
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
                if (!isset($this->entries[$index])) {
                    return false;
                }

                return [
                    'name' => $this->entries[$index],
                    'index' => $index,
                    'crc' => 0,
                    'size' => 0,
                    'mtime' => 0,
                    'comp_size' => 0,
                    'comp_method' => 0,
                    'encryption_method' => 0,
                ];
            }

            public function statName(string $name, int $flags = 0): array|false
            {
                $index = array_search($name, $this->entries, true);
                if ($index === false) {
                    return false;
                }

                return [
                    'name' => $name,
                    'index' => $index,
                    'crc' => 0,
                    'size' => 0,
                    'mtime' => 0,
                    'comp_size' => 0,
                    'comp_method' => 0,
                    'encryption_method' => 0,
                ];
            }
        };

        $archive->open(__DIR__ . '/_fixtures/' . $fixture, \ZipArchive::RDONLY);
        static::assertSame(\count($entries), $archive->numFiles);

        return $archive;
    }
}
