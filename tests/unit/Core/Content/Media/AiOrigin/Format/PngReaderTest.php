<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\AiOrigin\Format;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\AiOrigin\ByteReader;
use Shopware\Core\Content\Media\AiOrigin\ExifReader;
use Shopware\Core\Content\Media\AiOrigin\Format\PngReader;
use Shopware\Core\Content\Media\AiOrigin\ImageProvenance;
use Shopware\Core\Framework\Log\Package;
use Shopware\Tests\Unit\Core\Content\Media\AiOrigin\_fixtures\CountingStream;
use Shopware\Tests\Unit\Core\Content\Media\AiOrigin\_fixtures\ProvenanceImageBuilder as Image;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(PngReader::class)]
class PngReaderTest extends TestCase
{
    private PngReader $reader;

    protected function setUp(): void
    {
        $this->reader = new PngReader(new ExifReader());
    }

    public function testSupportsPngOnly(): void
    {
        foreach (['png'] as $extension) {
            static::assertTrue($this->reader->supports($extension));
        }

        static::assertFalse($this->reader->supports('jpg'));
    }

    public function testReadsTextChunksXmpAndC2pa(): void
    {
        $xmp = Image::xmp(Image::COMPOSITE);
        $store = Image::c2paStore(['urn:uuid:1' => []]);

        $provenance = $this->reader->read(ByteReader::fromString(Image::png([
            'tEXt' => "parameters\0a cat, Steps: 20, Sampler: Euler a",
            'iTXt' => "XML:com.adobe.xmp\0\0\0\0\0" . $xmp,
            'caBX' => $store,
        ])));

        static::assertEquals(new ImageProvenance(
            xmpPackets: [$xmp],
            c2paManifestStores: [$store],
            textChunks: ['parameters' => 'a cat, Steps: 20, Sampler: Euler a'],
        ), $provenance);
    }

    public function testSkipsTheImageDataWithoutReadingIt(): void
    {
        $pixels = str_repeat("\x00", 1_000_000);
        $png = Image::png(['IDAT' => $pixels, 'tEXt' => "parameters\0Steps: 20, Sampler: Euler"]);

        $provenance = $this->reader->read(ByteReader::fromStream(CountingStream::open($png)));

        static::assertSame(['parameters' => 'Steps: 20, Sampler: Euler'], $provenance->textChunks);
        static::assertLessThan(1_000, CountingStream::$bytesRead);
    }

    public function testReadsUncompressedInternationalText(): void
    {
        $provenance = $this->reader->read(ByteReader::fromString(Image::png(['iTXt' => "Description\0\0\0en\0Beschreibung\0Ein Bild"])));

        static::assertSame(['Description' => 'Ein Bild'], $provenance->textChunks);
    }

    public function testReadsExifFromTheExifChunk(): void
    {
        if (!\function_exists('exif_read_data')) {
            static::markTestSkipped('EXIF is read with ext-exif, which is optional.');
        }

        $provenance = $this->reader->read(ByteReader::fromString(Image::png(['eXIf' => Image::exif([0x0131 => 'Stable Diffusion XL'])])));

        static::assertSame(['Software' => 'Stable Diffusion XL'], $provenance->exif);
    }

    public function testCompressedTextIsNotRead(): void
    {
        $png = Image::png([
            'zTXt' => "prompt\0\0" . gzcompress('{"3":{"class_type":"KSampler"}}'),
            'iTXt' => "XML:com.adobe.xmp\0\x01\0\0\0" . gzcompress(Image::xmp(Image::TRAINED)),
        ]);

        static::assertTrue($this->reader->read(ByteReader::fromString($png))->isEmpty());
    }

    public function testCutOffFileYieldsNoMetadata(): void
    {
        $png = Image::png(['tEXt' => "parameters\0Steps: 20"]);

        static::assertTrue($this->reader->read(ByteReader::fromString(substr($png, 0, 40)))->isEmpty());
    }
}
