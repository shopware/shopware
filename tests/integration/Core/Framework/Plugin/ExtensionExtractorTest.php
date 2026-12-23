<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Plugin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\PluginExtractionException;
use Shopware\Core\Framework\Plugin\ExtensionExtractor;
use Shopware\Core\Framework\Plugin\PluginException;
use Shopware\Core\Framework\Plugin\PluginManagementService;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('framework')]
class ExtensionExtractorTest extends TestCase
{
    use KernelTestBehaviour;

    protected ContainerInterface $container;

    private Filesystem $filesystem;

    private ExtensionExtractor $extractor;

    /**
     * @var list<string>
     */
    private array $cleanupPaths = [];

    protected function setUp(): void
    {
        $this->container = static::getContainer();
        $this->filesystem = $this->container->get(Filesystem::class);
        $this->extractor = new ExtensionExtractor(
            [
                PluginManagementService::PLUGIN => __DIR__ . '/_fixtures/plugins',
                PluginManagementService::APP => __DIR__ . '/_fixtures/apps',
            ],
            $this->filesystem
        );
    }

    protected function tearDown(): void
    {
        if ($this->cleanupPaths !== []) {
            $this->filesystem->remove($this->cleanupPaths);
            $this->cleanupPaths = [];
        }
    }

    public function testExtractPlugin(): void
    {
        $this->filesystem->copy(__DIR__ . '/_fixtures/archives/SwagFashionTheme.zip', __DIR__ . '/_fixtures/SwagFashionTheme.zip');

        $archive = __DIR__ . '/_fixtures/SwagFashionTheme.zip';

        $this->extractor->extract($archive, false, PluginManagementService::PLUGIN);

        static::assertFileExists(__DIR__ . '/_fixtures/plugins/SwagFashionTheme');
        static::assertFileExists(__DIR__ . '/_fixtures/plugins/SwagFashionTheme/SwagFashionTheme.php');

        $this->filesystem->remove(__DIR__ . '/_fixtures/plugins/SwagFashionTheme');
    }

    public function testExtractWithInvalidAppManifest(): void
    {
        $this->filesystem->copy(__DIR__ . '/_fixtures/archives/InvalidManifestShippingApp.zip', __DIR__ . '/_fixtures/TestShippingApp.zip');

        $archive = __DIR__ . '/_fixtures/TestShippingApp.zip';

        static::assertFileDoesNotExist(__DIR__ . '/_fixtures/apps/TestShippingApp');

        $this->expectExceptionObject(AppException::xmlParsingException('TestShippingApp/manifest.xml', 'deliveryTime must not be empty'));
        $this->extractor->extract($archive, false, PluginManagementService::APP);
    }

    #[DataProvider('pathTraversalEntryProvider')]
    public function testExtractWithPathTraversal(string $maliciousEntry): void
    {
        $zipPath = __DIR__ . '/_fixtures/DirectoryTraversal.zip';
        $this->cleanupPaths[] = $zipPath;

        $archive = new \ZipArchive();
        $archive->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addEmptyDir('MyPlugin');
        $archive->addFromString($maliciousEntry, 'This should not exist outside of the MyPlugin directory');
        $archive->close();

        $this->expectExceptionObject(PluginException::pluginExtractionError('Directory Traversal detected'));
        $this->extractor->extract($zipPath, false, PluginManagementService::PLUGIN);
    }

    public static function pathTraversalEntryProvider(): \Generator
    {
        yield 'relative parent traversal' => ['MyPlugin/../../evil.php'];
        yield 'trailing parent directory segment' => ['MyPlugin/..'];
        yield 'bare parent directory entry' => ['..'];
    }

    public function testExtractRejectsSiblingDirectoryWithSharedPrefix(): void
    {
        $zipPath = __DIR__ . '/_fixtures/SiblingPrefix.zip';
        $siblingDir = __DIR__ . '/_fixtures/plugins/MyPluginSibling';
        $siblingMarker = $siblingDir . '/marker.txt';
        $this->cleanupPaths[] = $zipPath;
        $this->cleanupPaths[] = $siblingDir;

        $this->filesystem->dumpFile($siblingMarker, 'original');

        $archive = new \ZipArchive();
        $archive->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addEmptyDir('MyPlugin');
        $archive->addFromString('MyPlugin/readme.txt', 'hello');
        $archive->addFromString('MyPluginSibling/marker.txt', 'replacement');
        $archive->close();

        $expected = PluginException::pluginExtractionError(
            'Detected invalid file/directory MyPluginSibling/marker.txt in the plugin zip: MyPlugin'
        );

        try {
            $this->extractor->extract($zipPath, false, PluginManagementService::PLUGIN);
            static::fail('Expected PluginExtractionException to be thrown for sibling directory entry.');
        } catch (PluginExtractionException $e) {
            static::assertSame($expected->getMessage(), $e->getMessage());
        }

        static::assertStringEqualsFile($siblingMarker, 'original');
    }

    #[DataProvider('invalidFirstEntryProvider')]
    public function testExtractRejectsInvalidFirstEntry(string $entryName): void
    {
        $zipPath = __DIR__ . '/_fixtures/InvalidFirstEntry.zip';
        $this->cleanupPaths[] = $zipPath;

        $archive = new \ZipArchive();
        $archive->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addFromString($entryName, '<manifest/>');
        $archive->close();

        $this->expectExceptionObject(PluginException::pluginExtractionError(
            \sprintf('Detected invalid file/directory %s in the plugin zip', $entryName)
        ));
        $this->extractor->extract($zipPath, false, PluginManagementService::PLUGIN);
    }

    public static function invalidFirstEntryProvider(): \Generator
    {
        yield 'leading slash' => ['/manifest.xml'];
        yield 'first entry with backslash' => ['Evil\\x.php'];
    }

    public function testExtractRejectsDotPrefixEntry(): void
    {
        $zipPath = __DIR__ . '/_fixtures/DotPrefix.zip';
        $otherPluginDir = __DIR__ . '/_fixtures/plugins/OtherPlugin';
        $otherPluginFile = $otherPluginDir . '/x.php';
        $this->cleanupPaths[] = $zipPath;
        $this->cleanupPaths[] = $otherPluginDir;

        $archive = new \ZipArchive();
        $archive->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addEmptyDir('.');
        $archive->addFromString('./OtherPlugin/x.php', '<?php');
        $archive->close();

        $expected = PluginException::pluginExtractionError(
            'Detected invalid file/directory ./ in the plugin zip'
        );

        try {
            $this->extractor->extract($zipPath, false, PluginManagementService::PLUGIN);
            static::fail('Expected PluginExtractionException to be thrown for dot prefix entry.');
        } catch (PluginExtractionException $e) {
            static::assertSame($expected->getMessage(), $e->getMessage());
        }

        static::assertFileDoesNotExist($otherPluginFile);
    }

    public function testExtractRejectsBackslashEntry(): void
    {
        $zipPath = __DIR__ . '/_fixtures/BackslashEntry.zip';
        $this->cleanupPaths[] = $zipPath;

        $archive = new \ZipArchive();
        $archive->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $archive->addEmptyDir('MyPlugin');
        $archive->addFromString('MyPlugin\\marker.txt', 'outside');
        $archive->close();

        $this->expectExceptionObject(PluginException::pluginExtractionError(
            'Detected invalid file/directory MyPlugin\\marker.txt in the plugin zip: MyPlugin'
        ));
        $this->extractor->extract($zipPath, false, PluginManagementService::PLUGIN);
    }
}
