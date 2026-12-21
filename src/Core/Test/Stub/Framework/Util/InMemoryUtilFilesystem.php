<?php declare(strict_types=1);

namespace Shopware\Core\Test\Stub\Framework\Util;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * In-memory Symfony {@see Filesystem} double: the write methods a unit test needs, backed by an array, so
 * filesystem-consuming code can be driven without touching disk. The remaining writing methods of the parent
 * throw instead of falling through to the real disk. Seed existing files through the constructor
 * and read the result back with {@see self::dumpedFiles()}. Paths are canonicalized, so a directory exists once
 * it was created with mkdir() or any file or directory lies below it.
 *
 * @internal
 */
#[Package('framework')]
final class InMemoryUtilFilesystem extends Filesystem
{
    /**
     * @var array<string, string> keyed by canonical path
     */
    private array $files = [];

    /**
     * @var array<string, true> keyed by canonical path
     */
    private array $directories = [];

    /**
     * @param array<string, string> $files keyed by absolute path
     */
    public function __construct(array $files = [])
    {
        foreach ($files as $path => $content) {
            $this->files[Path::canonicalize($path)] = $content;
        }
    }

    /**
     * @param string|iterable<string> $dirs
     */
    public function mkdir(string|iterable $dirs, int $mode = 0o777): void
    {
        foreach ($this->canonicalize($dirs) as $dir) {
            $this->directories[$dir] = true;
        }
    }

    /**
     * @param string|iterable<string> $files
     */
    public function touch(string|iterable $files, ?int $time = null, ?int $atime = null): void
    {
        foreach ($this->canonicalize($files) as $file) {
            $this->files[$file] ??= '';
        }
    }

    /**
     * @param string|iterable<string> $files
     */
    public function exists(string|iterable $files): bool
    {
        $entries = [...array_keys($this->files), ...array_keys($this->directories)];

        foreach ($this->canonicalize($files) as $path) {
            if (array_filter($entries, fn (string $entry): bool => $this->isSameOrBelow($entry, $path)) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string|iterable<string> $files
     */
    public function remove(string|iterable $files): void
    {
        foreach ($this->canonicalize($files) as $path) {
            $keep = fn (string $entry): bool => !$this->isSameOrBelow($entry, $path);

            $this->files = array_filter($this->files, $keep, \ARRAY_FILTER_USE_KEY);
            $this->directories = array_filter($this->directories, $keep, \ARRAY_FILTER_USE_KEY);
        }
    }

    public function readFile(string $filename): string
    {
        $path = Path::canonicalize($filename);

        if (!\array_key_exists($path, $this->files)) {
            throw new IOException(\sprintf('Failed to read file "%s": file does not exist.', $filename));
        }

        return $this->files[$path];
    }

    public function dumpFile(string $filename, $content): void
    {
        $this->files[Path::canonicalize($filename)] = (string) $content;
    }

    public function appendToFile(string $filename, $content, bool $lock = false): void
    {
        $path = Path::canonicalize($filename);

        $this->files[$path] = ($this->files[$path] ?? '') . $content;
    }

    public function copy(string $originFile, string $targetFile, bool $overwriteNewerFiles = false): never
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    /**
     * @param \Traversable<mixed>|null $iterator
     * @param array<string, bool> $options
     */
    public function mirror(string $originDir, string $targetDir, ?\Traversable $iterator = null, array $options = []): never
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    public function rename(string $origin, string $target, bool $overwrite = false): never
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    public function tempnam(string $dir, string $prefix, string $suffix = ''): string
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    /**
     * @param string|iterable<string> $files
     */
    public function chmod(string|iterable $files, int $mode, int $umask = 0o000, bool $recursive = false): never
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    /**
     * @param string|iterable<string> $files
     */
    public function chown(string|iterable $files, string|int $user, bool $recursive = false): never
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    /**
     * @param string|iterable<string> $files
     */
    public function chgrp(string|iterable $files, string|int $group, bool $recursive = false): never
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    public function symlink(string $originDir, string $targetDir, bool $copyOnWindows = false): never
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    /**
     * @param string|iterable<string> $targetFiles
     */
    public function hardlink(string $originFile, string|iterable $targetFiles): never
    {
        throw new \LogicException(\sprintf('%s() is not supported by %s', __FUNCTION__, self::class));
    }

    /**
     * @return array<string, string>
     */
    public function dumpedFiles(): array
    {
        return $this->files;
    }

    /**
     * @param string|iterable<string> $paths
     *
     * @return list<string>
     */
    private function canonicalize(string|iterable $paths): array
    {
        $canonical = [];
        foreach (\is_iterable($paths) ? $paths : [$paths] as $path) {
            $canonical[] = Path::canonicalize($path);
        }

        return $canonical;
    }

    private function isSameOrBelow(string $entry, string $path): bool
    {
        return $entry === $path || str_starts_with($entry, rtrim($path, '/') . '/');
    }
}
