<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\AiOrigin\Format;

use Shopware\Core\Content\Media\AiOrigin\ByteReader;
use Shopware\Core\Content\Media\AiOrigin\ImageProvenance;
use Shopware\Core\Framework\Log\Package;

/**
 * Collects the provenance metadata of one image format, so that the AI origin processors can evaluate it.
 * Register an implementation with the `shopware.media.ai_origin.format_reader` tag.
 * Readers with a higher tag priority are asked first, and the first that supports the file extension reads the file.
 * Files of other formats only get a search for an XMP packet and their EXIF tags.
 *
 * @experimental stableVersion:v6.8.0 feature:MEDIA_AI_ORIGIN
 */
#[Package('discovery')]
interface ImageFormatReader
{
    /**
     * Metadata blocks above this size are skipped, and formats that have to be read completely are not read above it.
     * Detection must never exhaust the memory, because that error cannot be caught and would fail the upload.
     */
    public const MAX_METADATA_LENGTH = 16 * 1024 * 1024;

    /**
     * @param string $fileExtension lower case, without the dot
     */
    public function supports(string $fileExtension): bool;

    /**
     * Reads only the parts of the file that hold metadata, and skips the image data.
     *
     * @param ByteReader $file the whole file, positioned at its start
     */
    public function read(ByteReader $file): ImageProvenance;
}
