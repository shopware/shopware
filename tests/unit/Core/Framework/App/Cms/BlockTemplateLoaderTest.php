<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Cms;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Cms\BlockTemplateLoader;
use Shopware\Core\Framework\App\Cms\CmsExtensions;
use Shopware\Core\Framework\App\Exception\AppCmsExtensionException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(BlockTemplateLoader::class)]
class BlockTemplateLoaderTest extends TestCase
{
    private CmsExtensions $cmsExtensions;

    protected function setUp(): void
    {
        $this->cmsExtensions = CmsExtensions::createFromXmlFile(__DIR__ . '/../_fixtures/Resources/cms.xml');
        $this->cmsExtensions->setPath(__DIR__ . '/_fixtures/app');
    }

    public function testReadsBlockFiles(): void
    {
        $loader = new BlockTemplateLoader();

        static::assertSame("<div>preview</div>\n", $loader->getTemplateForBlock($this->cmsExtensions, 'my-block'));
        static::assertSame(".my-block {}\n", $loader->getStylesForBlock($this->cmsExtensions, 'my-block'));
    }

    #[DataProvider('blockWithoutFilesProvider')]
    #[TestDox('Reports the missing preview.html of $_dataName')]
    public function testReportsMissingTemplate(string $blockName): void
    {
        static::expectExceptionObject(AppException::cmsBlockFileMissing($blockName, 'preview.html'));

        (new BlockTemplateLoader())->getTemplateForBlock($this->cmsExtensions, $blockName);
    }

    #[DataProvider('blockWithoutFilesProvider')]
    #[TestDox('Reports the missing styles.css of $_dataName')]
    public function testReportsMissingStyles(string $blockName): void
    {
        static::expectExceptionObject(AppException::cmsBlockFileMissing($blockName, 'styles.css'));

        (new BlockTemplateLoader())->getStylesForBlock($this->cmsExtensions, $blockName);
    }

    /**
     * @return \Generator<string, array{blockName: string}>
     */
    public static function blockWithoutFilesProvider(): \Generator
    {
        yield 'a block directory without the file' => ['blockName' => 'empty-block'];
        yield 'a block without a directory' => ['blockName' => 'unknown-block'];
    }

    public function testRejectsTemplatesOutsideOfTheBlocksDirectory(): void
    {
        static::expectExceptionObject(AppException::cmsBlockOutsideOfBlocksDirectory('../../../outside'));

        (new BlockTemplateLoader())->getTemplateForBlock($this->cmsExtensions, '../../../outside');
    }

    public function testRejectsStylesOutsideOfTheBlocksDirectory(): void
    {
        static::expectExceptionObject(AppException::cmsBlockOutsideOfBlocksDirectory('../../../outside'));

        (new BlockTemplateLoader())->getStylesForBlock($this->cmsExtensions, '../../../outside');
    }

    public function testThrowsTheDeprecatedExceptionUntilTheNextMajor(): void
    {
        $loader = new BlockTemplateLoader();

        $exception = Feature::fake([], fn (): ?\Throwable => $this->catchException(fn (): string => $loader->getTemplateForBlock($this->cmsExtensions, '../../../outside')));
        static::assertInstanceOf(AppCmsExtensionException::class, $exception);

        $exception = Feature::fake(['v6.8.0.0'], fn (): ?\Throwable => $this->catchException(fn (): string => $loader->getTemplateForBlock($this->cmsExtensions, '../../../outside')));
        static::assertInstanceOf(AppException::class, $exception);
    }

    private function catchException(\Closure $closure): ?\Throwable
    {
        try {
            $closure();
        } catch (\Throwable $exception) {
            return $exception;
        }

        return null;
    }
}
