<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\AiOrigin\Format;

use Shopware\Core\Content\Media\AiOrigin\ByteReader;
use Shopware\Core\Content\Media\AiOrigin\ExifReader;
use Shopware\Core\Content\Media\AiOrigin\ImageProvenance;
use Shopware\Core\Framework\Log\Package;

/**
 * A PNG is a signature, then chunks: a 4 byte length, a 4 byte type, the data and a 4 byte CRC.
 *
 * - XMP: an iTXt text chunk with the keyword "XML:com.adobe.xmp"
 * - C2PA: the caBX chunk
 * - text: tEXt and iTXt (UTF-8) chunks, where Stable Diffusion tools write their parameters; compressed text is not read,
 *   because AI tools write plain text
 * - EXIF: the eXIf chunk
 *
 * @internal
 *
 * @experimental stableVersion:v6.8.0 feature:MEDIA_AI_ORIGIN
 */
#[Package('discovery')]
class PngReader implements ImageFormatReader
{
    private const SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const XMP_KEYWORD = 'XML:com.adobe.xmp';

    public function __construct(private readonly ExifReader $exifReader)
    {
    }

    public function supports(string $fileExtension): bool
    {
        return $fileExtension === 'png';
    }

    public function read(ByteReader $file): ImageProvenance
    {
        $xmp = [];
        $c2pa = [];
        $text = [];
        $exif = [];

        $file->skip(\strlen(self::SIGNATURE));
        while ($file->remaining() > 0) {
            $dataLength = $file->readUint32();
            $type = $file->readString(4);

            if ($type === 'IEND' || $dataLength > $file->remaining() - 4) {
                break; // end of the image, or a cut off file
            }

            $isText = $type === 'tEXt' || $type === 'iTXt';
            if (!$isText && $type !== 'caBX' && $type !== 'eXIf' || $dataLength > self::MAX_METADATA_LENGTH) {
                $file->skip($dataLength + 4); // image data or other chunks, and the CRC

                continue;
            }

            $data = $file->readString($dataLength);
            $file->skip(4); // CRC

            if ($type === 'caBX') {
                $c2pa[] = $data;
            } elseif ($type === 'eXIf') {
                $exif = $this->exifReader->read($data);
            } else {
                [$keyword, $value] = $this->readText($type, $data);

                if ($keyword === self::XMP_KEYWORD) {
                    $xmp[] = $value;
                } elseif ($keyword !== '') {
                    $text[$keyword] = $value;
                }
            }
        }

        return new ImageProvenance(xmpPackets: $xmp, c2paManifestStores: $c2pa, textChunks: $text, exif: $exif);
    }

    /**
     * - tEXt: keyword, null, Latin-1 text
     * - iTXt: keyword, null, compression flag, compression method, language tag, null, translated keyword, null, UTF-8 text
     *
     * @return array{string, string} keyword and UTF-8 text, an empty keyword if the text cannot be read or is compressed
     */
    private function readText(string $type, string $data): array
    {
        if (!str_contains($data, "\0")) {
            return ['', ''];
        }

        [$keyword, $rest] = explode("\0", $data, 2);

        if ($type === 'tEXt') {
            return [$keyword, mb_convert_encoding($rest, 'UTF-8', 'ISO-8859-1')];
        }

        $parts = explode("\0", substr($rest, 2), 3); // after the compression flag and method: language tag, translated keyword, text
        if (str_starts_with($rest, "\x01") || \count($parts) < 3) {
            return ['', ''];
        }

        return [$keyword, $parts[2]];
    }
}
