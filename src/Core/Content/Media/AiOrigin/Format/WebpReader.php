<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\AiOrigin\Format;

use Shopware\Core\Content\Media\AiOrigin\ByteReader;
use Shopware\Core\Content\Media\AiOrigin\ExifReader;
use Shopware\Core\Content\Media\AiOrigin\ImageProvenance;
use Shopware\Core\Framework\Log\Package;

/**
 * A WebP is a RIFF file: "RIFF", a size and "WEBP", then chunks of a 4 byte type, a little endian 4 byte size and
 * the data, padded to an even length.
 *
 * - XMP: the "XMP " chunk
 * - C2PA: the "C2PA" chunk
 * - EXIF: the "EXIF" chunk, a TIFF structure; the EXIF extension reads whole WebP files only since PHP 8.6
 *
 * @internal
 *
 * @experimental stableVersion:v6.8.0 feature:MEDIA_AI_ORIGIN
 */
#[Package('discovery')]
class WebpReader implements ImageFormatReader
{
    public function __construct(private readonly ExifReader $exifReader)
    {
    }

    public function supports(string $fileExtension): bool
    {
        return $fileExtension === 'webp';
    }

    public function read(ByteReader $file): ImageProvenance
    {
        $xmp = [];
        $c2pa = [];
        $exif = [];

        $webp = ByteReader::fromStream($file->stream(), position: 12, littleEndian: true); // after "RIFF", size and "WEBP"
        while ($webp->remaining() > 0) {
            $type = $webp->readString(4);
            $dataLength = $webp->readUint32();

            if ($dataLength > $webp->remaining()) {
                break; // a cut off file
            }

            if ($type !== 'XMP ' && $type !== 'C2PA' && $type !== 'EXIF' || $dataLength > self::MAX_METADATA_LENGTH) {
                $webp->skip($dataLength + $dataLength % 2); // image data or other chunks, and the padding

                continue;
            }

            $data = ByteReader::fromString($webp->readString($dataLength));
            $webp->skip($dataLength % 2); // padding to an even length

            if ($type === 'XMP ') {
                $xmp[] = $data->readRest();
            } elseif ($type === 'C2PA') {
                $c2pa[] = $data->readRest();
            } elseif ($type === 'EXIF') {
                $data->skipIfNext("Exif\0\0"); // some writers keep the JPEG style header
                $exif = $this->exifReader->read($data->readRest());
            }
        }

        return new ImageProvenance(xmpPackets: $xmp, c2paManifestStores: $c2pa, exif: $exif);
    }
}
