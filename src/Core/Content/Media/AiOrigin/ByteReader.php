<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\AiOrigin;

use Shopware\Core\Framework\Log\Package;

/**
 * Reads values one after another from binary data, like a file pointer.
 * The data is a seekable stream, so bytes that are skipped are never read, for example the pixels of an image file.
 * Integers are unsigned and big endian unless the reader is created for little endian data.
 *
 * Reading past the end never fails: strings are cut short and integers are 0.
 * Where a length comes from the data, callers compare it with {@see self::remaining()} first.
 *
 * @internal
 */
#[Package('discovery')]
final class ByteReader
{
    /**
     * @param resource $stream
     */
    private function __construct(
        private readonly mixed $stream,
        private readonly int $size,
        private readonly bool $littleEndian,
    ) {
    }

    /**
     * @param resource $stream a seekable stream, for example an opened file
     */
    public static function fromStream(mixed $stream, int $position = 0, bool $littleEndian = false): self
    {
        // read exactly what is asked for: PHP's read buffer would read 8 KB ahead and drop it again on every seek
        stream_set_read_buffer($stream, 0);
        $reader = new self($stream, (int) (fstat($stream)['size'] ?? 0), $littleEndian);
        $reader->seek($position);

        return $reader;
    }

    public static function fromString(string $data, int $position = 0, bool $littleEndian = false): self
    {
        $stream = fopen('php://memory', 'r+b');
        \assert(\is_resource($stream));
        fwrite($stream, $data);

        $reader = new self($stream, \strlen($data), $littleEndian);
        $reader->seek($position);

        return $reader;
    }

    public function remaining(): int
    {
        return max(0, $this->size - $this->position());
    }

    /**
     * Moves forward, or backward for a negative length, without reading. It stays within the data.
     */
    public function skip(int $length): void
    {
        $this->seek($this->position() + $length);
    }

    /**
     * The underlying stream, for functions that read streams themselves, such as `exif_read_data()`.
     * They can move its position.
     *
     * @return resource
     */
    public function stream(): mixed
    {
        return $this->stream;
    }

    /**
     * Moves past `$expected` if the data continues with it, for example a signature or a magic number.
     */
    public function skipIfNext(string $expected): bool
    {
        $position = $this->position();
        if ($this->readString(\strlen($expected)) === $expected) {
            return true;
        }

        $this->seek($position);

        return false;
    }

    /**
     * Reads at most the remaining bytes, so a broken length from the data cannot allocate more memory than the data has.
     */
    public function readString(int $length): string
    {
        $length = min($length, $this->remaining());
        if ($length <= 0) {
            return '';
        }

        return (string) stream_get_contents($this->stream, $length);
    }

    public function readRest(): string
    {
        return (string) stream_get_contents($this->stream);
    }

    public function readByte(): int
    {
        return $this->readInteger(1, 'C', 'C');
    }

    public function readUint16(): int
    {
        return $this->readInteger(2, 'n', 'v');
    }

    public function readUint32(): int
    {
        return $this->readInteger(4, 'N', 'V');
    }

    public function readUint64(): int
    {
        return $this->readInteger(8, 'J', 'P');
    }

    private function position(): int
    {
        return (int) ftell($this->stream);
    }

    private function seek(int $position): void
    {
        fseek($this->stream, max(0, min($this->size, $position)));
    }

    private function readInteger(int $length, string $bigEndianFormat, string $littleEndianFormat): int
    {
        $bytes = $this->readString($length);
        if (\strlen($bytes) < $length) {
            return 0;
        }

        $value = unpack($this->littleEndian ? $littleEndianFormat : $bigEndianFormat, $bytes);

        return \is_array($value) && \is_int($value[1] ?? null) ? $value[1] : 0;
    }
}
