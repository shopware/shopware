<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Thumbnail\Processor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaType\ImageType;
use Shopware\Core\Content\Media\MediaType\MediaType;
use Shopware\Core\Content\Media\Thumbnail\Processor\ImagickThumbnailProcessor;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ImagickThumbnailProcessor::class)]
#[RequiresPhpExtension('imagick')]
class ImagickThumbnailProcessorTest extends TestCase
{
    private ImagickThumbnailProcessor $processor;

    private \Imagick $image;

    protected function setUp(): void
    {
        $this->processor = new ImagickThumbnailProcessor();
        $this->image = $this->processor->createImageFromString(
            (string) file_get_contents(__DIR__ . '/../fixtures/shopware-logo.png')
        );
        static::assertSame(266, $this->processor->getHeight($this->image));
        static::assertSame(499, $this->processor->getWidth($this->image));
    }

    public function testItRotates(): void
    {
        $image = $this->processor->rotate($this->image, 90);

        static::assertSame(499, $this->processor->getHeight($image));
        static::assertSame(266, $this->processor->getWidth($image));
    }

    public function testItRotatesCounterClockwise(): void
    {
        $source = new \Imagick();
        $source->newImage(2, 1, new \ImagickPixel('red'), 'png');
        $source->importImagePixels(1, 0, 1, 1, 'RGB', \Imagick::PIXEL_CHAR, [0, 0, 255]);

        $image = $this->processor->rotate($this->processor->createImageFromString($source->getImageBlob()), 90);

        static::assertSame(['r' => 0, 'g' => 0, 'b' => 255, 'a' => 1], $image->getImagePixelColor(0, 0)->getColor());
        static::assertSame(['r' => 255, 'g' => 0, 'b' => 0, 'a' => 1], $image->getImagePixelColor(0, 1)->getColor());
    }

    /**
     * @param array{r: int, g: int, b: int, a: int} $expectedColor
     */
    #[DataProvider('backgroundDataProvider')]
    public function testItFillsTheBackgroundOfATransparentImage(MediaType $mediaType, array $expectedColor): void
    {
        $source = new \Imagick();
        $source->newImage(4, 4, new \ImagickPixel('transparent'), 'png');

        $image = $this->processor->createNewImage(
            $this->processor->createImageFromString($source->getImageBlob()),
            $mediaType,
            ['width' => 4, 'height' => 4],
            ['width' => 2, 'height' => 2]
        );

        static::assertSame($expectedColor, $image->getImagePixelColor(0, 0)->getColor());
    }

    public static function backgroundDataProvider(): \Generator
    {
        yield 'white without the transparent flag' => [new ImageType(), ['r' => 255, 'g' => 255, 'b' => 255, 'a' => 1]];
        yield 'kept transparent with the transparent flag' => [(new ImageType())->addFlag(ImageType::TRANSPARENT), ['r' => 0, 'g' => 0, 'b' => 0, 'a' => 0]];
    }

    public function testItKeepsTheSourceFormatForAnUnknownMimeType(): void
    {
        $binary = $this->processor->convertImage($this->image, 'image/bmp', 50);

        static::assertSame('image/png', $this->detectMimeType($binary));
    }

    #[DataProvider('mediaTypeDataProvider')]
    public function testItCreatesNewImages(MediaType $mediaType): void
    {
        $image = $this->processor->createNewImage(
            $this->image,
            $mediaType,
            ['width' => 499, 'height' => 266],
            ['width' => 250, 'height' => 133]
        );

        static::assertSame(133, $this->processor->getHeight($image));
        static::assertSame(250, $this->processor->getWidth($image));
    }

    public static function mediaTypeDataProvider(): \Generator
    {
        yield 'image' => [new ImageType()];
        yield 'image transparent' => [(new ImageType())->addFlag(ImageType::TRANSPARENT)];
    }

    /**
     * @param list<string> $expectedMimeTypes
     */
    #[DataProvider('mimeTypeDataProvider')]
    public function testItConvertsImage(string $mimeType, array $expectedMimeTypes): void
    {
        $binary = $this->processor->convertImage($this->image, $mimeType, 50);

        static::assertContains($this->detectMimeType($binary), $expectedMimeTypes);
    }

    public static function mimeTypeDataProvider(): \Generator
    {
        yield 'image/png' => ['image/png', ['image/png']];
        yield 'image/gif' => ['image/gif', ['image/gif']];
        yield 'image/jpg' => ['image/jpg', ['image/jpg', 'image/jpeg']];
        yield 'image/jpeg' => ['image/jpeg', ['image/jpg', 'image/jpeg']];
        yield 'image/webp' => ['image/webp', ['image/webp']];
    }

    public function testItConvertsImageToAvif(): void
    {
        if (!\in_array('AVIF', \Imagick::queryFormats('AVIF'), true)) {
            static::markTestSkipped('ImageMagick does not know AVIF');
        }

        $binary = $this->processor->convertImage($this->image, 'image/avif', 50);

        // ImageMagick can list AVIF without an encoder delegate (libheif with libaom) compiled in
        if ($binary === '') {
            static::markTestSkipped('ImageMagick has no AVIF encoder');
        }

        static::assertSame('image/avif', $this->detectMimeType($binary));
    }

    public function testConvertImageProducesProgressiveJpeg(): void
    {
        $binary = $this->processor->convertImage($this->image, 'image/jpeg', 80);

        static::assertNotSame('', $binary);
        $image = new \Imagick();
        $image->readImageBlob($binary);
        static::assertSame(\Imagick::INTERLACE_JPEG, $image->getImageInterlaceScheme());
    }

    private function detectMimeType(string $binary): string
    {
        return (new \finfo(\FILEINFO_MIME_TYPE))->buffer($binary) ?: '';
    }
}
