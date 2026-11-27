<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\AiOrigin;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Shopware\Core\Content\Media\AiOrigin\Format\ImageFormatReader;
use Shopware\Core\Content\Media\AiOrigin\Processor\AiOriginProcessorInterface;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Decides whether an image file was made or changed with generative AI.
 *
 * The format reader for the file extension collects the metadata of the file once into an {@see ImageProvenance},
 * then the processors are asked in priority order. Only JPEG, PNG and WebP are read, the formats AI tools write.
 * Containers are read without an image library, because GD drops all metadata and Imagick is optional.
 *
 * Adobe apps can publish the C2PA manifest to Adobe's Content Credentials cloud instead of embedding it,
 * and leave only its URL in the XMP property `dcterms:provenance`. Such a manifest is fetched, but only from that cloud,
 * because the URL comes from an untrusted file.
 *
 * @internal
 *
 * @experimental stableVersion:v6.8.0 feature:MEDIA_AI_ORIGIN
 */
#[Package('discovery')]
class AiOriginDetector
{
    private const PHP_READ_BUFFER_SIZE = 8192;

    private const DUBLIN_CORE_TERMS_NAMESPACE = 'http://purl.org/dc/terms/';

    private const REMOTE_MANIFEST_URL_PREFIX = 'https://cai-manifests.adobe.com/manifests/';

    /**
     * @param iterable<ImageFormatReader> $formatReaders
     * @param iterable<AiOriginProcessorInterface> $processors
     */
    public function __construct(
        private readonly iterable $formatReaders,
        private readonly iterable $processors,
        private readonly FilesystemOperator $filesystemPublic,
        private readonly FilesystemOperator $filesystemPrivate,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * Reads a stored file, for example one that was uploaded to the storage directly and never passed this server.
     * A file that cannot be opened has no AI origin.
     */
    public function detectFromStorage(string $path, string $fileExtension, bool $private): ?MediaAiOrigin
    {
        $filesystem = $private ? $this->filesystemPrivate : $this->filesystemPublic;

        try {
            $stream = $filesystem->readStream($path);
        } catch (FilesystemException) {
            return null;
        }

        try {
            return $this->detect($stream, $fileExtension);
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @param resource $stream the file, for example the stream that is written to the media storage. A seekable stream
     *                         is read from its start and rewound afterwards; it stays open either way. A stream that
     *                         cannot seek, such as a file read back from S3, is first copied to a temporary stream,
     *                         which reads the whole file
     */
    public function detect(mixed $stream, string $fileExtension): ?MediaAiOrigin
    {
        $formatReader = $this->findFormatReader(strtolower($fileExtension));
        if ($formatReader === null) {
            return null;
        }

        $seekable = stream_get_meta_data($stream)['seekable'];
        $file = $seekable ? $stream : $this->copyToTemporaryStream($stream);

        try {
            $provenance = $formatReader->read(ByteReader::fromStream($file));
        } finally {
            if ($seekable) {
                rewind($stream);
                stream_set_read_buffer($stream, self::PHP_READ_BUFFER_SIZE); // as PHP opened it, see ByteReader::fromStream()
            } else {
                fclose($file);
            }
        }

        if ($provenance->isEmpty()) {
            return null;
        }

        if ($provenance->c2paManifestStores === []) {
            $provenance = ImageProvenance::withRemoteManifestStore($provenance, $this->fetchRemoteManifestStore($provenance));
        }

        foreach ($this->processors as $processor) {
            $origin = $processor->process($provenance);
            if ($origin !== null) {
                return $origin;
            }
        }

        return null;
    }

    /**
     * The format readers skip the image data by seeking, so a stream that cannot seek is copied first.
     * A temporary stream stays in memory up to 2 MB and moves to a temporary file beyond that.
     *
     * @param resource $stream
     *
     * @return resource
     */
    private function copyToTemporaryStream(mixed $stream): mixed
    {
        $copy = fopen('php://temp', 'r+b');
        \assert(\is_resource($copy));
        stream_copy_to_stream($stream, $copy);
        rewind($copy);

        return $copy;
    }

    /**
     * Redirects are not followed, so a fetch cannot leave the cloud. A failing or too large response is no signal.
     *
     * @return list<string> the fetched store, or none
     */
    private function fetchRemoteManifestStore(ImageProvenance $provenance): array
    {
        foreach ($provenance->xmpValues(self::DUBLIN_CORE_TERMS_NAMESPACE, 'provenance') as $url) {
            if (!str_starts_with($url, self::REMOTE_MANIFEST_URL_PREFIX)) {
                continue;
            }

            try {
                $response = $this->httpClient->request('GET', $url, [
                    'headers' => ['Accept' => 'application/c2pa'],
                    'max_redirects' => 0,
                    'timeout' => 2,
                    'max_duration' => 5,
                ]);

                if ($response->getStatusCode() !== 200) {
                    return [];
                }

                $store = '';
                foreach ($this->httpClient->stream($response) as $chunk) {
                    $store .= $chunk->getContent();

                    if (\strlen($store) > ImageFormatReader::MAX_METADATA_LENGTH) {
                        $response->cancel();

                        return [];
                    }
                }

                return [$store];
            } catch (\Throwable) {
                return [];
            }
        }

        return [];
    }

    private function findFormatReader(string $fileExtension): ?ImageFormatReader
    {
        foreach ($this->formatReaders as $formatReader) {
            if ($formatReader->supports($fileExtension)) {
                return $formatReader;
            }
        }

        return null;
    }
}
