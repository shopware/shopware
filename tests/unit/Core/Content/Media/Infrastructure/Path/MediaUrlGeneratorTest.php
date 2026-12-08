<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Infrastructure\Path;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Core\Params\UrlParams;
use Shopware\Core\Content\Media\Core\Params\UrlParamsSource;
use Shopware\Core\Content\Media\Infrastructure\Path\MediaUrlGenerator;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MediaUrlGenerator::class)]
class MediaUrlGeneratorTest extends TestCase
{
    #[DataProvider('generateProvider')]
    public function testGenerate(UrlParams $params, ?string $expected): void
    {
        $generator = new MediaUrlGenerator(
            new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']),
        );

        if ($expected === null) {
            $this->expectException(MediaException::class);
        }

        $url = $generator->generate([$params]);

        static::assertSame([$expected], $url);
    }

    public static function generateProvider(): \Generator
    {
        yield 'Test with empty path' => [
            new UrlParams('id', UrlParamsSource::MEDIA, '', null),
            'http://localhost:8000/',
        ];

        yield 'Test with path' => [
            new UrlParams('id', UrlParamsSource::MEDIA, 'test.jpg', null),
            'http://localhost:8000/test.jpg',
        ];

        yield 'Test with longer path' => [
            new UrlParams('id', UrlParamsSource::MEDIA, 'media/foo/3a/test.jpg', null),
            'http://localhost:8000/media/foo/3a/test.jpg',
        ];

        yield 'Test with date' => [
            new UrlParams('id', UrlParamsSource::MEDIA, 'test.jpg', new \DateTimeImmutable('2021-01-01')),
            'http://localhost:8000/test.jpg?ts=1609459200',
        ];

        yield 'Test with path is an external url' => [
            new UrlParams('id', UrlParamsSource::MEDIA, 'https://test.com/photo/flower.jpg', null),
            'https://test.com/photo/flower.jpg',
        ];

        yield 'Test with external url with query string and date' => [
            new UrlParams('id', UrlParamsSource::MEDIA, 'https://example.com/getMedia?id=123', new \DateTimeImmutable('2021-01-01')),
            'https://example.com/getMedia?id=123&ts=1609459200',
        ];
    }

    public function testWithActive68Major(): void
    {
        $params = new UrlParams('id', UrlParamsSource::MEDIA, 'media/foo/3a/test file.jpg', null);
        $generator = new MediaUrlGenerator(
            new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']),
        );

        $url = $generator->generate([$params]);

        static::assertSame(['http://localhost:8000/media/foo/3a/test%20file.jpg'], $url);
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the MEDIA_URL_PATH_ENCODING flag
     */
    #[DisabledFeatures(['v6.8.0.0', 'MEDIA_URL_PATH_ENCODING'])]
    public function testWithInactiveMediaUrlPathEncoding(): void
    {
        $params = new UrlParams('id', UrlParamsSource::MEDIA, 'media/foo/3a/test file.jpg', null);
        $generator = new MediaUrlGenerator(
            new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']),
        );

        $url = $generator->generate([$params]);

        static::assertSame(['http://localhost:8000/media/foo/3a/test file.jpg'], $url);
    }

    public function testWithActive68MajorKeepsLiteralPercentInStoragePath(): void
    {
        $params = new UrlParams('id', UrlParamsSource::MEDIA, 'media/ab/cd/50%20off.jpg', null);
        $generator = new MediaUrlGenerator(
            new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']),
        );

        $url = $generator->generate([$params]);

        static::assertSame(['http://localhost:8000/media/ab/cd/50%2520off.jpg'], $url);
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the MEDIA_URL_PATH_ENCODING flag
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testMediaUrlEncodingCanBeEnabledWithoutTheMajorFlag(): void
    {
        $params = new UrlParams('id', UrlParamsSource::MEDIA, 'media/foo/3a/test file.jpg', null);
        $generator = new MediaUrlGenerator(
            new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']),
        );

        $url = $generator->generate([$params]);

        static::assertSame(['http://localhost:8000/media/foo/3a/test%20file.jpg'], $url);
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the MEDIA_URL_PATH_ENCODING flag
     */
    #[DisabledFeatures(['MEDIA_URL_PATH_ENCODING'])]
    public function testMediaUrlEncodingCanBeDisabledWithTheMajorFlag(): void
    {
        $params = new UrlParams('id', UrlParamsSource::MEDIA, 'media/foo/3a/test file.jpg', null);
        $generator = new MediaUrlGenerator(
            new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']),
        );

        $url = $generator->generate([$params]);

        static::assertSame(['http://localhost:8000/media/foo/3a/test file.jpg'], $url);
    }
}
