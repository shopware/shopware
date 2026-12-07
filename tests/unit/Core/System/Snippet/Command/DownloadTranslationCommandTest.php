<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\Snippet\Command;

use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Snippet\Command\DownloadTranslationCommand;
use Shopware\Core\System\Snippet\DataTransfer\Language\LanguageCollection;
use Shopware\Core\System\Snippet\DataTransfer\PluginMapping\PluginMappingCollection;
use Shopware\Core\System\Snippet\Service\AbstractTranslationLoader;
use Shopware\Core\System\Snippet\Service\TranslationArchiveLoader;
use Shopware\Core\System\Snippet\SnippetException;
use Shopware\Core\System\Snippet\Struct\TranslationConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(DownloadTranslationCommand::class)]
class DownloadTranslationCommandTest extends TestCase
{
    /**
     * @var AbstractTranslationLoader&MockObject
     */
    private AbstractTranslationLoader $translationLoader;

    private TranslationArchiveLoader&Stub $archiveLoader;

    protected function setUp(): void
    {
        $this->translationLoader = $this->createMock(AbstractTranslationLoader::class);
        $this->archiveLoader = static::createStub(TranslationArchiveLoader::class);
    }

    public function testDownloadsAllConfiguredLocalesWithoutDatabaseActivation(): void
    {
        $archiveLoader = $this->createMock(TranslationArchiveLoader::class);
        $archiveLoader->expects($this->never())->method('download');
        $this->archiveLoader = $archiveLoader;
        $this->translationLoader->expects($this->exactly(2))
            ->method('download')
            ->with(static::callback(
                static fn (string $locale): bool => \in_array($locale, ['de-DE', 'es-ES'], true)
            ));

        $tester = new CommandTester($this->createCommand(null));

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
    }

    public function testDownloadsAllConfiguredLocalesFromTheArchive(): void
    {
        $archiveLoader = $this->createMock(TranslationArchiveLoader::class);
        $archiveLoader->expects($this->once())->method('download')->with(['de-DE', 'es-ES']);
        $this->archiveLoader = $archiveLoader;
        $this->translationLoader->expects($this->never())->method('download');

        $tester = new CommandTester($this->createCommand(new Uri('http://localhost:8000/manifest.json')));

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        static::assertStringContainsString('Downloaded the translations from the translation archive.', $tester->getDisplay());
    }

    public function testDownloadsEachLocaleWhenTheArchiveCannotBeUsed(): void
    {
        $this->archiveLoader->method('download')
            ->willThrowException(SnippetException::translationArchiveUnavailable('the archive is no zip file'));
        $this->translationLoader->expects($this->exactly(2))->method('download');

        $tester = new CommandTester($this->createCommand(new Uri('http://localhost:8000/manifest.json')));

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        static::assertStringContainsString(
            'The translation archive cannot be used: the archive is no zip file. Downloading the translation files one by one.',
            $tester->getDisplay(),
        );
    }

    public function testDownloadsTheRequestedPackage(): void
    {
        $archiveLoader = $this->createMock(TranslationArchiveLoader::class);
        $archiveLoader->expects($this->once())->method('downloadPackage')->with(['de-DE', 'es-ES'], '2026-12-01-c33e3ef');
        $archiveLoader->expects($this->never())->method('download');
        $this->archiveLoader = $archiveLoader;
        $this->translationLoader->expects($this->never())->method('download');

        $tester = new CommandTester($this->createCommand(new Uri('http://localhost:8000/manifest.json')));

        $tester->execute(['--package' => '2026-12-01-c33e3ef']);

        $tester->assertCommandIsSuccessful();
        static::assertStringContainsString('Downloaded the translation package "2026-12-01-c33e3ef".', $tester->getDisplay());
    }

    /**
     * @param array<string, string> $input
     */
    #[DataProvider('provideShopwareVersions')]
    public function testDownloadsThePackageOfAShopwareVersion(array $input, string $package): void
    {
        $archiveLoader = $this->createMock(TranslationArchiveLoader::class);
        $archiveLoader->expects($this->once())->method('downloadPackage')->with(['de-DE', 'es-ES'], $package);
        $this->archiveLoader = $archiveLoader;
        $this->translationLoader->expects($this->never())->method('download');

        $tester = new CommandTester($this->createCommand(null));

        $tester->execute($input);

        $tester->assertCommandIsSuccessful();
        static::assertStringContainsString(\sprintf('Downloaded the translation package "%s".', $package), $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function provideShopwareVersions(): iterable
    {
        yield 'release gets the package prefix' => [['--release' => '6.7.16.2'], 'v6.7.16.2'];
        yield 'prefixed release is not prefixed twice' => [['--release' => 'v6.7.16.2'], 'v6.7.16.2'];
        yield 'major loads the package that follows the major' => [['--major' => '6.7'], 'v6.7'];
        yield 'prefixed major is not prefixed twice' => [['--major' => 'v6.7'], 'v6.7'];
        yield 'first packaged release' => [['--release' => '6.7.2.0'], 'v6.7.2.0'];
        yield 'later major' => [['--major' => '6.8'], 'v6.8'];
        yield 'two digit major is newer than the first packaged one' => [['--major' => '6.10'], 'v6.10'];
    }

    public function testFailsWithoutDownloadingEachLocaleWhenThePackageCannotBeUsed(): void
    {
        $this->archiveLoader->method('downloadPackage')
            ->willThrowException(SnippetException::translationArchiveUnavailable(
                'the manifest "http://localhost:8000/v6.7.16.2/manifest.json" cannot be read',
                new \RuntimeException('404 Not Found'),
            ));
        $this->translationLoader->expects($this->never())->method('download');

        $tester = new CommandTester($this->createCommand(new Uri('http://localhost:8000/manifest.json')));

        $tester->execute(['--package' => 'v6.7.16.2']);

        static::assertSame(Command::FAILURE, $tester->getStatusCode());
        static::assertStringContainsString(
            'The translation archive cannot be used: the manifest "http://localhost:8000/v6.7.16.2/manifest.json" cannot be read (404 Not Found)',
            $tester->getDisplay(),
        );
    }

    /**
     * @param array<string, string> $input
     */
    #[DataProvider('provideInvalidInput')]
    public function testRejectsInvalidInputWithoutDownloading(array $input, string $message): void
    {
        $archiveLoader = $this->createMock(TranslationArchiveLoader::class);
        $archiveLoader->expects($this->never())->method('downloadPackage');
        $archiveLoader->expects($this->never())->method('download');
        $this->archiveLoader = $archiveLoader;
        $this->translationLoader->expects($this->never())->method('download');

        $tester = new CommandTester($this->createCommand(new Uri('http://localhost:8000/manifest.json')));

        $tester->execute($input);

        static::assertSame(Command::INVALID, $tester->getStatusCode());
        static::assertStringContainsString($message, $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function provideInvalidInput(): iterable
    {
        yield 'package together with a release' => [
            ['--package' => 'v6.7.16.2', '--release' => '6.7.16.2'],
            'Use only one of --package, --release and --major.',
        ];
        yield 'release together with a major' => [
            ['--release' => '6.7.16.2', '--major' => '6.7'],
            'Use only one of --package, --release and --major.',
        ];
        yield 'release without a patch version' => [
            ['--release' => '6.7.16'],
            '"6.7.16" is not a valid Shopware release, e.g. 6.7.16.2.',
        ];
        yield 'major given as a release' => [
            ['--release' => '6.7'],
            '"6.7" is not a valid Shopware release, e.g. 6.7.16.2.',
        ];
        yield 'major with a minor version' => [
            ['--major' => '6.7.16'],
            '"6.7.16" is not a valid Shopware major, e.g. 6.7.',
        ];
        yield 'release older than the first package' => [
            ['--release' => '6.7.1.2'],
            'Translation packages are available from Shopware 6.7.2.0 on.',
        ];
        yield 'release of an older major' => [
            ['--release' => 'v6.6.10.32'],
            'Translation packages are available from Shopware 6.7.2.0 on.',
        ];
        yield 'major older than the first package' => [
            ['--major' => '6.6'],
            'Translation packages are available from Shopware 6.7.2.0 on.',
        ];
    }

    private function createCommand(?Uri $archiveManifestUrl): DownloadTranslationCommand
    {
        return new DownloadTranslationCommand(
            $this->translationLoader,
            new TranslationConfig(
                new Uri('http://localhost:8000'),
                ['de-DE', 'es-ES'],
                [],
                new LanguageCollection(),
                new PluginMappingCollection(),
                new Uri('http://localhost:8000/metadata.json'),
                [],
                archiveManifestUrl: $archiveManifestUrl,
            ),
            $this->archiveLoader,
        );
    }
}
