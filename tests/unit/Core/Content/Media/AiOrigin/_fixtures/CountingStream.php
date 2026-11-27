<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\AiOrigin\_fixtures;

use Shopware\Core\Framework\Log\Package;

/**
 * A seekable stream over a string that counts how many bytes were read from it,
 * to show that a reader skips image data instead of reading it.
 *
 * @internal
 */
#[Package('discovery')]
class CountingStream
{
    private const PROTOCOL = 'ai-origin-counting';

    public static int $bytesRead = 0;

    /**
     * @var resource|null
     */
    public $context;

    private static string $data = '';

    private int $position = 0;

    /**
     * @return resource
     */
    public static function open(string $data)
    {
        if (!\in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        self::$data = $data;
        self::$bytesRead = 0;

        $stream = fopen(self::PROTOCOL . '://data', 'rb');
        \assert(\is_resource($stream));
        // PHP reads a stream wrapper in chunks of 8 KB; a chunk size of 1 passes the requested lengths through
        stream_set_chunk_size($stream, 1);

        return $stream;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$data, $this->position, $count);
        $this->position += \strlen($chunk);
        self::$bytesRead += \strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= \strlen(self::$data);
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        $position = match ($whence) {
            \SEEK_CUR => $this->position + $offset,
            \SEEK_END => \strlen(self::$data) + $offset,
            default => $offset,
        };

        if ($position < 0) {
            return false;
        }

        $this->position = $position;

        return true;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true; // PHP applies the read buffer setting itself
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => \strlen(self::$data)];
    }
}
