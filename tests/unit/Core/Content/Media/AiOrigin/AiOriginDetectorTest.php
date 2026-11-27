<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\AiOrigin;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\AiOrigin\AiOriginDetector;
use Shopware\Core\Content\Media\AiOrigin\ByteReader;
use Shopware\Core\Content\Media\AiOrigin\ExifReader;
use Shopware\Core\Content\Media\AiOrigin\Format\ImageFormatReader;
use Shopware\Core\Content\Media\AiOrigin\Format\JpegReader;
use Shopware\Core\Content\Media\AiOrigin\Format\PngReader;
use Shopware\Core\Content\Media\AiOrigin\Format\WebpReader;
use Shopware\Core\Content\Media\AiOrigin\ImageProvenance;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOrigin;
use Shopware\Core\Content\Media\AiOrigin\Processor\AiOriginProcessorInterface;
use Shopware\Core\Content\Media\AiOrigin\Processor\C2paProcessor;
use Shopware\Core\Content\Media\AiOrigin\Processor\XmpDigitalSourceTypeProcessor;
use Shopware\Core\Framework\Log\Package;
use Shopware\Tests\Unit\Core\Content\Media\AiOrigin\_fixtures\ProvenanceImageBuilder as Image;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(AiOriginDetector::class)]
class AiOriginDetectorTest extends TestCase
{
    public function testFirstProcessorWithAResultWins(): void
    {
        $detector = $this->detector([
            new FixedAiOriginProcessor(null),
            new FixedAiOriginProcessor(MediaAiOrigin::Modified),
            new FixedAiOriginProcessor(MediaAiOrigin::Generated),
        ]);

        static::assertSame(MediaAiOrigin::Modified, $detector->detect($this->stream(Image::jpeg(comment: 'any')), 'jpg'));
    }

    public function testNoProcessorResultIsNull(): void
    {
        static::assertNull($this->detector([new FixedAiOriginProcessor(null)])->detect($this->stream(Image::jpeg(comment: 'any')), 'jpg'));
    }

    public function testImageWithoutMetadataSkipsProcessors(): void
    {
        $processor = new FixedAiOriginProcessor(MediaAiOrigin::Generated);

        static::assertNull($this->detector([$processor])->detect($this->stream(Image::jpeg()), 'jpg'));
        static::assertNull($processor->provenance);
    }

    public function testRewindsTheStreamAndLeavesItOpenForTheStorageWrite(): void
    {
        $jpeg = Image::jpeg(xmpPackets: [Image::xmp(Image::TRAINED)]);
        $stream = $this->stream($jpeg);

        $this->detector([new FixedAiOriginProcessor(null)])->detect($stream, 'jpg');

        static::assertIsResource($stream);
        static::assertSame(0, ftell($stream));
        static::assertSame($jpeg, stream_get_contents($stream));
    }

    public function testDetectsFromTheStoredFileInThePublicOrPrivateFilesystem(): void
    {
        $public = $this->emptyFilesystem();
        $public->write('media/ab/generated.jpg', Image::jpeg(xmpPackets: [Image::xmp(Image::TRAINED)]));
        $private = $this->emptyFilesystem();
        $private->write('media/ab/modified.jpg', Image::jpeg(xmpPackets: [Image::xmp(Image::COMPOSITE)]));

        $detector = $this->detector([new XmpDigitalSourceTypeProcessor()], $public, $private);

        static::assertSame(MediaAiOrigin::Generated, $detector->detectFromStorage('media/ab/generated.jpg', 'jpg', private: false));
        static::assertSame(MediaAiOrigin::Modified, $detector->detectFromStorage('media/ab/modified.jpg', 'jpg', private: true));
        static::assertNull($detector->detectFromStorage('media/ab/generated.jpg', 'jpg', private: true));
    }

    public function testStoredFileThatCannotBeOpenedHasNoAiOrigin(): void
    {
        $processor = new FixedAiOriginProcessor(MediaAiOrigin::Generated);

        static::assertNull($this->detector([$processor])->detectFromStorage('media/missing.jpg', 'jpg', private: false));
        static::assertNull($processor->provenance);
    }

    public function testHandsTheMetadataOfTheFormatReaderToTheProcessors(): void
    {
        $processor = new FixedAiOriginProcessor(null);

        $this->detector([$processor])->detect($this->stream(Image::png(['tEXt' => "parameters\0Steps: 20"])), 'png');

        static::assertSame(['parameters' => 'Steps: 20'], $processor->provenance?->textChunks);
    }

    public function testChoosesTheFormatReaderByFileExtensionInAnyCase(): void
    {
        $processor = new FixedAiOriginProcessor(null);

        $this->detector([$processor])->detect($this->stream(Image::png(['tEXt' => "parameters\0Steps: 20"])), 'PNG');

        static::assertSame(['parameters' => 'Steps: 20'], $processor->provenance?->textChunks);
    }

    public function testFormatsWithoutAFormatReaderAreNotRead(): void
    {
        $processor = new FixedAiOriginProcessor(MediaAiOrigin::Generated);
        $stream = $this->stream("GIF89a\x01\x00\x01\x00XMP DataXMP" . Image::xmp(Image::TRAINED) . "\x00\x3B");

        static::assertNull($this->detector([$processor])->detect($stream, 'gif'));
        static::assertNull($processor->provenance);
        static::assertSame(0, ftell($stream));
    }

    public function testFilesUnderAWrongExtensionOrCutOffCauseNoErrors(): void
    {
        $store = Image::c2paStore(['urn:uuid:1' => ['actions' => [['action' => 'c2pa.created', 'digitalSourceType' => Image::TRAINED]]]]);
        $images = [
            Image::jpeg(xmpPackets: [Image::xmp(Image::TRAINED)], c2paSegments: Image::app11Segments($store, chunkSize: 40), comment: 'c'),
            Image::png(['tEXt' => "prompt\0{\"1\":{\"class_type\":\"K\"}}", 'iTXt' => "XML:com.adobe.xmp\0\0\0\0\0" . Image::xmp(Image::TRAINED), 'caBX' => $store]),
            Image::webp(['XMP ' => Image::xmp(Image::TRAINED), 'C2PA' => $store]),
        ];

        // the strictest error handler a project could have, even for warnings silenced with @
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            foreach ($images as $image) {
                foreach ([\strlen($image), 100, 50, 13, 0] as $length) {
                    foreach (['jpg', 'png', 'webp'] as $extension) {
                        $this->detector([new FixedAiOriginProcessor(null)])->detect($this->stream(substr($image, 0, $length)), $extension);
                    }
                }
            }
        } finally {
            restore_error_handler();
        }

        $this->addToAssertionCount(1);
    }

    public function testAFormatReaderCanAddAnotherFileExtension(): void
    {
        $processor = new FixedAiOriginProcessor(null);
        $tiffReader = new FixedFormatReader('tiff', new ImageProvenance(exif: ['Software' => 'Midjourney']));

        (new AiOriginDetector([$tiffReader], [$processor], $this->emptyFilesystem(), $this->emptyFilesystem(), new MockHttpClient()))->detect($this->stream('II*'), 'tiff');

        static::assertSame(['Software' => 'Midjourney'], $processor->provenance?->exif);
    }

    public function testFetchesAManifestStoreThatIsOnlyPublishedToTheAdobeCloud(): void
    {
        $url = 'https://cai-manifests.adobe.com/manifests/urn-c2pa-6ef4cecd-6a38-45d2-992f-52b84d62a93c';
        $httpClient = new MockHttpClient(function (string $method, string $requestedUrl, array $options): MockResponse {
            static::assertSame('GET', $method);
            static::assertSame('https://cai-manifests.adobe.com/manifests/urn-c2pa-6ef4cecd-6a38-45d2-992f-52b84d62a93c', $requestedUrl);
            static::assertContains('Accept: application/c2pa', $options['headers']);
            static::assertSame(0, $options['max_redirects']);

            return new MockResponse(self::generatedManifestStore());
        });

        $origin = $this->detector([new C2paProcessor()], httpClient: $httpClient)->detect($this->stream(self::jpegWithProvenance($url)), 'jpg');

        static::assertSame(MediaAiOrigin::Generated, $origin);
        static::assertSame(1, $httpClient->getRequestsCount());
    }

    public function testDoesNotFetchManifestsFromOtherHosts(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::generatedManifestStore()));

        foreach (['https://internal.example/manifests/x', 'http://cai-manifests.adobe.com/manifests/x', 'https://cai-manifests.adobe.com.example/manifests/x'] as $url) {
            static::assertNull($this->detector([new C2paProcessor()], httpClient: $httpClient)->detect($this->stream(self::jpegWithProvenance($url)), 'jpg'));
        }

        static::assertSame(0, $httpClient->getRequestsCount());
    }

    public function testDoesNotFetchWhenTheFileEmbedsAManifestStore(): void
    {
        $httpClient = new MockHttpClient(new MockResponse(self::generatedManifestStore()));
        $jpeg = Image::jpeg(
            xmpPackets: [self::provenanceXmp('https://cai-manifests.adobe.com/manifests/x')],
            c2paSegments: Image::app11Segments(Image::c2paStore(['urn:uuid:1' => ['actions' => [['action' => 'c2pa.created', 'digitalSourceType' => Image::COMPOSITE]]]])),
        );

        static::assertSame(MediaAiOrigin::Modified, $this->detector([new C2paProcessor()], httpClient: $httpClient)->detect($this->stream($jpeg), 'jpg'));
        static::assertSame(0, $httpClient->getRequestsCount());
    }

    public function testFailingOrTooLargeRemoteManifestIsNoSignal(): void
    {
        $url = 'https://cai-manifests.adobe.com/manifests/x';
        $responses = [
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('', ['error' => 'timeout']),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://internal.example/']]),
            // a valid store, but padded beyond the limit
            new MockResponse((static function (): \Generator {
                yield self::generatedManifestStore();
                yield str_repeat("\0", ImageFormatReader::MAX_METADATA_LENGTH);
            })()),
        ];

        foreach ($responses as $response) {
            $origin = $this->detector([new C2paProcessor()], httpClient: new MockHttpClient($response))->detect($this->stream(self::jpegWithProvenance($url)), 'jpg');

            static::assertNull($origin);
        }
    }

    public function testTheFirstFormatReaderForTheExtensionReadsTheFile(): void
    {
        $processor = new FixedAiOriginProcessor(null);
        $formatReaders = [
            new FixedFormatReader('jpg', new ImageProvenance(textChunks: ['Comment' => 'first'])),
            new FixedFormatReader('jpg', new ImageProvenance(textChunks: ['Comment' => 'second'])),
        ];

        (new AiOriginDetector($formatReaders, [$processor], $this->emptyFilesystem(), $this->emptyFilesystem(), new MockHttpClient()))->detect($this->stream(''), 'jpg');

        static::assertSame(['Comment' => 'first'], $processor->provenance?->textChunks);
    }

    /**
     * @param list<AiOriginProcessorInterface> $processors
     */
    private function detector(
        array $processors,
        ?FilesystemOperator $filesystemPublic = null,
        ?FilesystemOperator $filesystemPrivate = null,
        ?HttpClientInterface $httpClient = null,
    ): AiOriginDetector {
        $exifReader = new ExifReader();
        $formatReaders = [new JpegReader($exifReader), new PngReader($exifReader), new WebpReader($exifReader)];

        return new AiOriginDetector(
            $formatReaders,
            $processors,
            $filesystemPublic ?? $this->emptyFilesystem(),
            $filesystemPrivate ?? $this->emptyFilesystem(),
            $httpClient ?? new MockHttpClient(),
        );
    }

    private static function generatedManifestStore(): string
    {
        return Image::c2paStore(['urn:uuid:1' => ['actions' => [['action' => 'c2pa.created', 'digitalSourceType' => Image::TRAINED]]]]);
    }

    private static function provenanceXmp(string $url): string
    {
        return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description rdf:about="" xmlns:dcterms="http://purl.org/dc/terms/" dcterms:provenance="' . $url . '"/>'
            . '</rdf:RDF></x:xmpmeta>';
    }

    private static function jpegWithProvenance(string $url): string
    {
        return Image::jpeg(xmpPackets: [self::provenanceXmp($url)]);
    }

    private function emptyFilesystem(): FilesystemOperator
    {
        return new Filesystem(new InMemoryFilesystemAdapter());
    }

    /**
     * @return resource
     */
    private function stream(string $bytes): mixed
    {
        $stream = fopen('php://memory', 'r+b');
        static::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}

/**
 * @internal
 */
class FixedAiOriginProcessor implements AiOriginProcessorInterface
{
    public ?ImageProvenance $provenance = null;

    public function __construct(private readonly ?MediaAiOrigin $origin)
    {
    }

    public function process(ImageProvenance $provenance): ?MediaAiOrigin
    {
        $this->provenance = $provenance;

        return $this->origin;
    }
}

/**
 * @internal
 */
class FixedFormatReader implements ImageFormatReader
{
    public function __construct(
        private readonly string $fileExtension,
        private readonly ImageProvenance $provenance,
    ) {
    }

    public function supports(string $fileExtension): bool
    {
        return $fileExtension === $this->fileExtension;
    }

    public function read(ByteReader $file): ImageProvenance
    {
        return $this->provenance;
    }
}
