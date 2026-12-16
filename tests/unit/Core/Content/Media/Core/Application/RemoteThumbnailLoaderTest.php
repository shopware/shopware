<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Core\Application;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Content\Media\Core\Application\RemoteThumbnailLoader;
use Shopware\Core\Content\Media\Extension\ResolveRemoteThumbnailUrlExtension;
use Shopware\Core\Content\Media\Infrastructure\Path\MediaUrlGenerator;
use Shopware\Core\Content\Media\MediaType\ImageType;
use Shopware\Core\Content\Media\MediaType\MediaType;
use Shopware\Core\Framework\Adapter\Filesystem\PrefixFilesystem;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(RemoteThumbnailLoader::class)]
class RemoteThumbnailLoaderTest extends TestCase
{
    /**
     * @param array<array<string, string>> $thumbnailSizes
     * @param array{media: string, thumbnails: array<string>} $expected
     */
    #[DataProvider('loadProvider')]
    public function testLoad(IdsCollection $ids, PartialEntity $entity, array $thumbnailSizes, array $expected): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']);

        $prefixFilesystem = static::createStub(PrefixFilesystem::class);
        $prefixFilesystem->method('publicUrl')->willReturn('http://localhost:8000');

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
            $thumbnailSizes,
            [[
                'folder_id' => $ids->get('mediaFolderId'),
                'configuration_id' => $ids->get('mediaFolderConfigurationId'),
                'create_thumbnails' => '1',
            ]]
        );

        $dispatcher = new EventDispatcher();
        $extensionDispatcher = new ExtensionDispatcher($dispatcher);

        $loader = new RemoteThumbnailLoader(
            new MediaUrlGenerator($filesystem),
            $connection,
            $prefixFilesystem,
            $extensionDispatcher,
            new StaticSystemConfigService(),
            '{mediaUrl}/{mediaPath}?width={width}&ts={mediaUpdatedAt}'
        );

        $loader->load([$entity]);

        $actual = [$entity->get('id') => $entity->get('url')];

        static::assertArrayHasKey($ids->get('media'), $actual);
        static::assertSame($expected['media'], $actual[$ids->get('media')]);

        if ($thumbnailSizes !== []) {
            static::assertIsIterable($entity->get('thumbnails'));

            foreach ($entity->get('thumbnails') as $thumbnail) {
                static::assertInstanceOf(MediaThumbnailEntity::class, $thumbnail);
                static::assertTrue(\in_array($thumbnail->get('url'), $expected['thumbnails'], true));
                static::assertSame($ids->get('media'), $thumbnail->getMediaId());
            }
        }
    }

    public static function loadProvider(): \Generator
    {
        $ids = new IdsCollection();
        yield 'Test without updated at' => [
            $ids,
            (new PartialEntity())->assign([
                'id' => $ids->get('media'),
                'path' => 'foo/bar.png',
                'mediaFolderId' => $ids->get('mediaFolderId'),
                'private' => false,
            ]),
            [
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '200', 'height' => '200'],
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '400', 'height' => '400'],
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '600', 'height' => '600'],
            ],
            [
                'media' => 'http://localhost:8000/foo/bar.png',
                'thumbnails' => [
                    'http://localhost:8000/foo/bar.png?width=200&ts=',
                    'http://localhost:8000/foo/bar.png?width=400&ts=',
                    'http://localhost:8000/foo/bar.png?width=600&ts=',
                ],
            ],
        ];

        yield 'Test with updated at' => [
            $ids,
            (new PartialEntity())->assign([
                'id' => $ids->get('media'),
                'path' => 'foo/bar.png',
                'mediaFolderId' => $ids->get('mediaFolderId'),
                'updatedAt' => new \DateTimeImmutable('2000-01-01'),
                'private' => false,
            ]),
            [
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '200', 'height' => '200'],
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '400', 'height' => '400'],
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '600', 'height' => '600'],
            ],
            [
                'media' => 'http://localhost:8000/foo/bar.png?ts=946684800',
                'thumbnails' => [
                    'http://localhost:8000/foo/bar.png?width=200&ts=946684800',
                    'http://localhost:8000/foo/bar.png?width=400&ts=946684800',
                    'http://localhost:8000/foo/bar.png?width=600&ts=946684800',
                ],
            ],
        ];

        yield 'Test without thumbnail sizes' => [
            $ids,
            (new PartialEntity())->assign([
                'id' => $ids->get('media'),
                'path' => 'foo/bar.png',
                'mediaFolderId' => $ids->get('mediaFolderId'),
                'private' => false,
            ]),
            [],
            [
                'media' => 'http://localhost:8000/foo/bar.png',
                'thumbnails' => [],
            ],
        ];

        yield 'Test with media path is an external url' => [
            $ids,
            (new PartialEntity())->assign([
                'id' => $ids->get('media'),
                'path' => 'https://test.com/photo/flower.jpg',
                'mediaFolderId' => $ids->get('mediaFolderId'),
                'updatedAt' => new \DateTimeImmutable('2000-01-01'),
                'private' => false,
            ]),
            [
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '200', 'height' => '200'],
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '400', 'height' => '400'],
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '600', 'height' => '600'],
            ],
            [
                'media' => 'https://test.com/photo/flower.jpg?ts=946684800',
                'thumbnails' => [
                    'https://test.com/photo/flower.jpg?width=200&ts=946684800',
                    'https://test.com/photo/flower.jpg?width=400&ts=946684800',
                    'https://test.com/photo/flower.jpg?width=600&ts=946684800',
                ],
            ],
        ];
    }

    /**
     * @param list<string> $expectedThumbnails
     */
    #[DataProvider('mediaTypeProvider')]
    public function testLoadAddsNoThumbnailsForVectorGraphics(?MediaType $mediaType, array $expectedThumbnails): void
    {
        $ids = new IdsCollection();

        $prefixFilesystem = static::createStub(PrefixFilesystem::class);
        $prefixFilesystem->method('publicUrl')->willReturn('http://localhost:8000');

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
            [
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '280', 'height' => '280'],
            ],
            [[
                'folder_id' => $ids->get('mediaFolderId'),
                'configuration_id' => $ids->get('mediaFolderConfigurationId'),
                'create_thumbnails' => '1',
            ]]
        );

        $loader = new RemoteThumbnailLoader(
            new MediaUrlGenerator(new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000'])),
            $connection,
            $prefixFilesystem,
            new ExtensionDispatcher(new EventDispatcher()),
            new StaticSystemConfigService(),
            '{mediaUrl}/{mediaPath}?width={width}'
        );

        $entity = (new PartialEntity())->assign([
            'id' => $ids->get('media'),
            'path' => 'foo/logo.file',
            'mediaFolderId' => $ids->get('mediaFolderId'),
            'private' => false,
        ]);

        if ($mediaType !== null) {
            $entity->assign(['mediaType' => $mediaType]);
        }

        $loader->load([$entity]);

        static::assertSame('http://localhost:8000/foo/logo.file', $entity->get('url'));

        $thumbnails = $entity->get('thumbnails');
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertSame($expectedThumbnails, array_values($thumbnails->map(static fn (MediaThumbnailEntity $thumbnail): string => $thumbnail->getUrl())));
    }

    public static function mediaTypeProvider(): \Generator
    {
        yield 'raster image gets thumbnails' => [
            new ImageType(),
            ['http://localhost:8000/foo/logo.file?width=280'],
        ];

        yield 'transparent raster image gets thumbnails' => [
            (new ImageType())->addFlag(ImageType::TRANSPARENT),
            ['http://localhost:8000/foo/logo.file?width=280'],
        ];

        yield 'animated image keeps thumbnails, as a remote service may resize it' => [
            (new ImageType())->addFlag(ImageType::ANIMATED),
            ['http://localhost:8000/foo/logo.file?width=280'],
        ];

        yield 'vector graphic gets no thumbnails, as the original would be returned at its own size' => [
            (new ImageType())->addFlag(ImageType::VECTOR_GRAPHIC),
            [],
        ];

        yield 'media without loaded media type keeps thumbnails' => [
            null,
            ['http://localhost:8000/foo/logo.file?width=280'],
        ];
    }

    /**
     * @param list<array{configuration_id: string, media_thumbnail_size_id: string, width: string, height: string}> $configuredSizes
     * @param list<array{folder_id: string, configuration_id: string, create_thumbnails: string}> $folderConfigurations
     * @param list<array{width: int, height: int}> $fallbackSizes
     * @param list<array{url: string, width: int, height: int}> $expectedThumbnails
     */
    #[DataProvider('fallbackThumbnailProvider')]
    public function testLoadFallbackThumbnails(
        IdsCollection $ids,
        array $configuredSizes,
        array $folderConfigurations,
        array $fallbackSizes,
        array $expectedThumbnails,
        bool $shouldLookupFolders
    ): void {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']);

        $connection = static::createMock(Connection::class);
        $connection->expects($shouldLookupFolders ? $this->exactly(2) : $this->once())
            ->method('fetchAllAssociative')
            ->willReturnOnConsecutiveCalls($configuredSizes, $folderConfigurations);

        $prefixFilesystem = static::createStub(PrefixFilesystem::class);
        $prefixFilesystem->method('publicUrl')->willReturn('http://localhost:8000');

        $loader = new RemoteThumbnailLoader(
            new MediaUrlGenerator($filesystem),
            $connection,
            $prefixFilesystem,
            new ExtensionDispatcher(new EventDispatcher()),
            new StaticSystemConfigService(),
            '{mediaUrl}/{mediaPath}?width={width}&height={height}',
            $fallbackSizes
        );

        $entity = (new PartialEntity())->assign([
            'id' => $ids->get('media'),
            'path' => 'foo/bar.png',
            'mediaFolderId' => $ids->get('mediaFolderId'),
            'private' => false,
        ]);

        $loader->load([$entity]);

        static::assertSame('http://localhost:8000/foo/bar.png', $entity->get('url'));
        $thumbnails = \array_values(\iterator_to_array($entity->get('thumbnails')));
        static::assertCount(\count($expectedThumbnails), $thumbnails);

        foreach ($expectedThumbnails as $index => $expectedThumbnail) {
            static::assertInstanceOf(MediaThumbnailEntity::class, $thumbnails[$index]);
            static::assertSame($expectedThumbnail['url'], $thumbnails[$index]->getUrl());
            static::assertSame($expectedThumbnail['width'], $thumbnails[$index]->getWidth());
            static::assertSame($expectedThumbnail['height'], $thumbnails[$index]->getHeight());
        }
    }

    public static function fallbackThumbnailProvider(): \Generator
    {
        $ids = new IdsCollection();
        $fallbackSizes = [
            ['width' => 320, 'height' => 180],
            ['width' => 640, 'height' => 360],
        ];

        yield 'enabled folder without configured sizes uses fallback sizes' => [
            $ids,
            [],
            [[
                'folder_id' => $ids->get('mediaFolderId'),
                'configuration_id' => $ids->get('mediaFolderConfigurationId'),
                'create_thumbnails' => '1',
            ]],
            $fallbackSizes,
            [
                ['url' => 'http://localhost:8000/foo/bar.png?width=320&height=180', 'width' => 320, 'height' => 180],
                ['url' => 'http://localhost:8000/foo/bar.png?width=640&height=360', 'width' => 640, 'height' => 360],
            ],
            true,
        ];

        yield 'enabled folder uses configured sizes instead of fallback sizes' => [
            $ids,
            [
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '200', 'height' => '100'],
            ],
            [[
                'folder_id' => $ids->get('mediaFolderId'),
                'configuration_id' => $ids->get('mediaFolderConfigurationId'),
                'create_thumbnails' => '1',
            ]],
            $fallbackSizes,
            [
                ['url' => 'http://localhost:8000/foo/bar.png?width=200&height=100', 'width' => 200, 'height' => 100],
            ],
            true,
        ];

        yield 'disabled folder does not use configured or fallback sizes' => [
            $ids,
            [
                ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '200', 'height' => '100'],
            ],
            [[
                'folder_id' => $ids->get('mediaFolderId'),
                'configuration_id' => $ids->get('mediaFolderConfigurationId'),
                'create_thumbnails' => '0',
            ]],
            $fallbackSizes,
            [],
            true,
        ];

        yield 'unknown folder has no fallback thumbnails' => [
            $ids,
            [],
            [],
            $fallbackSizes,
            [],
            true,
        ];

        yield 'enabled folder with empty fallback has no thumbnails' => [
            $ids,
            [],
            [[
                'folder_id' => $ids->get('mediaFolderId'),
                'configuration_id' => $ids->get('mediaFolderConfigurationId'),
                'create_thumbnails' => '1',
            ]],
            [],
            [],
            false,
        ];
    }

    public function testFallbackThumbnailSizeIdIsStableAfterReset(): void
    {
        $ids = new IdsCollection();
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']);

        $folderConfiguration = [[
            'folder_id' => $ids->get('mediaFolderId'),
            'configuration_id' => $ids->get('mediaFolderConfigurationId'),
            'create_thumbnails' => '1',
        ]];

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls([], $folderConfiguration, [], $folderConfiguration);

        $prefixFilesystem = static::createStub(PrefixFilesystem::class);
        $prefixFilesystem->method('publicUrl')->willReturn('http://localhost:8000');

        $loader = new RemoteThumbnailLoader(
            new MediaUrlGenerator($filesystem),
            $connection,
            $prefixFilesystem,
            new ExtensionDispatcher(new EventDispatcher()),
            new StaticSystemConfigService(),
            '{mediaUrl}/{mediaPath}?width={width}&height={height}',
            [['width' => 320, 'height' => 180]]
        );

        $entity = (new PartialEntity())->assign([
            'id' => $ids->get('media'),
            'path' => 'foo/bar.png',
            'mediaFolderId' => $ids->get('mediaFolderId'),
            'private' => false,
        ]);

        $loader->load([$entity]);
        $thumbnails = $entity->get('thumbnails');
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        $thumbnail = $thumbnails->first();
        static::assertInstanceOf(MediaThumbnailEntity::class, $thumbnail);

        $loader->reset();
        $loader->load([$entity]);
        $thumbnailsAfterReset = $entity->get('thumbnails');
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnailsAfterReset);
        $thumbnailAfterReset = $thumbnailsAfterReset->first();
        static::assertInstanceOf(MediaThumbnailEntity::class, $thumbnailAfterReset);

        static::assertSame($thumbnail->getMediaThumbnailSizeId(), $thumbnailAfterReset->getMediaThumbnailSizeId());
    }

    public function testReset(): void
    {
        $ids = new IdsCollection();
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']);

        $thumbnailSizes = [
            ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '200', 'height' => '200'],
            ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '400', 'height' => '400'],
        ];

        $folderConfigurations = [[
            'folder_id' => $ids->get('mediaFolderId'),
            'configuration_id' => $ids->get('mediaFolderConfigurationId'),
            'create_thumbnails' => '1',
        ]];

        $queryCount = 0;
        $connection = $this->createMock(Connection::class);
        // Each lookup of the thumbnail sizes issues two queries: sizes first, then folder configurations
        $connection->expects($this->exactly(4))
            ->method('fetchAllAssociative')
            ->willReturnCallback(static function () use (&$queryCount, $thumbnailSizes, $folderConfigurations): array {
                return ++$queryCount % 2 === 1 ? $thumbnailSizes : $folderConfigurations;
            });

        $entity = (new PartialEntity())->assign([
            'id' => $ids->get('media'),
            'path' => 'foo/bar.png',
            'mediaFolderId' => $ids->get('mediaFolderId'),
            'private' => false,
        ]);

        $dispatcher = new EventDispatcher();
        $extensionDispatcher = new ExtensionDispatcher($dispatcher);

        $loader = new RemoteThumbnailLoader(
            new MediaUrlGenerator($filesystem),
            $connection,
            static::createStub(PrefixFilesystem::class),
            $extensionDispatcher,
            new StaticSystemConfigService(),
            '{mediaUrl}/{mediaPath}?width={width}&ts={mediaUpdatedAt}'
        );

        // The second load reuses the memoized sizes, only the load after the reset queries again
        $loader->load([$entity]);
        $loader->load([$entity]);
        $loader->reset();
        $loader->load([$entity]);

        $thumbnails = $entity->get('thumbnails');
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertCount(2, $thumbnails);
    }

    public function testExtensionSkipThumbnail(): void
    {
        $ids = new IdsCollection();
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000']);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnOnConsecutiveCalls([], [[
            'folder_id' => $ids->get('mediaFolderId'),
            'configuration_id' => $ids->get('mediaFolderConfigurationId'),
            'create_thumbnails' => '1',
        ]]);

        $entity = (new PartialEntity())->assign([
            'id' => $ids->get('media'),
            'path' => 'foo/bar.png',
            'mediaFolderId' => $ids->get('mediaFolderId'),
            'private' => false,
        ]);

        $dispatcher = new EventDispatcher();
        $extensionDispatcher = new ExtensionDispatcher($dispatcher);

        $prefixFilesystem = static::createStub(PrefixFilesystem::class);
        $prefixFilesystem->method('publicUrl')->willReturn('http://localhost:8000');

        $loader = new RemoteThumbnailLoader(
            new MediaUrlGenerator($filesystem),
            $connection,
            $prefixFilesystem,
            $extensionDispatcher,
            new StaticSystemConfigService(),
            '{mediaUrl}/{mediaPath}?width={width}&ts={mediaUpdatedAt}',
            [
                ['width' => 200, 'height' => 200],
                ['width' => 400, 'height' => 400],
            ]
        );

        $dispatcher->addListener(
            ResolveRemoteThumbnailUrlExtension::NAME . '.pre',
            static function (ResolveRemoteThumbnailUrlExtension $event): void {
                if ($event->width === '400') {
                    $event->result = null;
                    $event->stopPropagation();
                }
            }
        );

        $loader->load([$entity]);

        $thumbnails = $entity->get('thumbnails');
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertCount(1, $thumbnails);

        $thumbnail = $thumbnails->first();
        static::assertInstanceOf(MediaThumbnailEntity::class, $thumbnail);
        static::assertSame('http://localhost:8000/foo/bar.png?width=200&ts=', $thumbnail->getUrl());
    }

    public function testLoadPrefersStoredThumbnailsWhenEnabled(): void
    {
        $ids = new IdsCollection();

        $loader = $this->createLoaderWithStoredThumbnails(
            $ids,
            [
                [
                    'id' => $ids->get('externalThumbnail'),
                    'media_id' => $ids->get('mediaWithExternalThumbnails'),
                    'media_thumbnail_size_id' => null,
                    'width' => '400',
                    'height' => '300',
                    'path' => 'https://images.example.com/product_400.jpg',
                    'created_at' => '2000-01-01 00:00:00.000',
                    'updated_at' => null,
                ],
                [
                    'id' => $ids->get('localThumbnail'),
                    'media_id' => $ids->get('mediaWithLocalThumbnails'),
                    'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'),
                    'width' => '800',
                    'height' => '600',
                    'path' => 'thumbnail/foo/bar_800x600.png',
                    'created_at' => '2000-01-01 00:00:00.000',
                    'updated_at' => '2000-01-02 00:00:00.000',
                ],
            ],
            preferStoredThumbnails: true
        );

        $mediaWithExternalThumbnails = $this->createMedia($ids->get('mediaWithExternalThumbnails'), 'https://images.example.com/product.jpg', $ids->get('mediaFolderId'));
        $mediaWithLocalThumbnails = $this->createMedia($ids->get('mediaWithLocalThumbnails'), 'foo/bar.png', $ids->get('mediaFolderId'));
        $mediaWithoutStoredThumbnails = $this->createMedia($ids->get('mediaWithoutStoredThumbnails'), 'foo/baz.png', $ids->get('mediaFolderId'));
        $mediaWithoutFolder = $this->createMedia($ids->get('mediaWithoutFolder'), 'foo/qux.png', null);

        $loader->load([$mediaWithExternalThumbnails, $mediaWithLocalThumbnails, $mediaWithoutStoredThumbnails, $mediaWithoutFolder]);

        $externalThumbnail = $this->getThumbnails($mediaWithExternalThumbnails)->first();
        static::assertInstanceOf(MediaThumbnailEntity::class, $externalThumbnail);
        static::assertCount(1, $this->getThumbnails($mediaWithExternalThumbnails));
        static::assertSame($ids->get('externalThumbnail'), $externalThumbnail->getId());
        static::assertSame($ids->get('mediaWithExternalThumbnails'), $externalThumbnail->getMediaId());
        static::assertSame('https://images.example.com/product_400.jpg?ts=946684800', $externalThumbnail->getUrl());
        static::assertSame(400, $externalThumbnail->getWidth());
        static::assertSame(300, $externalThumbnail->getHeight());

        $localThumbnail = $this->getThumbnails($mediaWithLocalThumbnails)->first();
        static::assertInstanceOf(MediaThumbnailEntity::class, $localThumbnail);
        static::assertCount(1, $this->getThumbnails($mediaWithLocalThumbnails));
        static::assertSame('http://localhost:8000/thumbnail/foo/bar_800x600.png?ts=946771200', $localThumbnail->getUrl());
        static::assertSame($ids->get('mediaThumbnailSizeId'), $localThumbnail->getMediaThumbnailSizeId());

        static::assertSame(
            ['http://localhost:8000/foo/baz.png?width=200'],
            array_values($this->getThumbnails($mediaWithoutStoredThumbnails)->map(static fn (MediaThumbnailEntity $thumbnail): string => $thumbnail->getUrl()))
        );

        static::assertCount(0, $this->getThumbnails($mediaWithoutFolder));
    }

    public function testLoadIgnoresStoredThumbnailsWhenDisabled(): void
    {
        $ids = new IdsCollection();

        $loader = $this->createLoaderWithStoredThumbnails(
            $ids,
            [[
                'id' => $ids->get('externalThumbnail'),
                'media_id' => $ids->get('media'),
                'media_thumbnail_size_id' => null,
                'width' => '400',
                'height' => '300',
                'path' => 'https://images.example.com/product_400.jpg',
                'created_at' => '2000-01-01 00:00:00.000',
                'updated_at' => null,
            ]],
            preferStoredThumbnails: false
        );

        $media = $this->createMedia($ids->get('media'), 'foo/bar.png', $ids->get('mediaFolderId'));

        $loader->load([$media]);

        static::assertSame(
            ['http://localhost:8000/foo/bar.png?width=200'],
            array_values($this->getThumbnails($media)->map(static fn (MediaThumbnailEntity $thumbnail): string => $thumbnail->getUrl()))
        );
    }

    /**
     * @param list<array<string, string|null>> $storedThumbnails
     */
    private function createLoaderWithStoredThumbnails(IdsCollection $ids, array $storedThumbnails, bool $preferStoredThumbnails): RemoteThumbnailLoader
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($preferStoredThumbnails ? $this->exactly(3) : $this->exactly(2))
            ->method('fetchAllAssociative')
            ->willReturnCallback(static function (string $sql) use ($ids, $storedThumbnails): array {
                if (preg_match('/FROM media_thumbnail\s/', $sql) === 1) {
                    return $storedThumbnails;
                }

                if (str_contains($sql, 'FROM media_folder_configuration_media_thumbnail_size')) {
                    return [
                        ['configuration_id' => $ids->get('mediaFolderConfigurationId'), 'media_thumbnail_size_id' => $ids->get('mediaThumbnailSizeId'), 'width' => '200', 'height' => '200'],
                    ];
                }

                return [[
                    'folder_id' => $ids->get('mediaFolderId'),
                    'configuration_id' => $ids->get('mediaFolderConfigurationId'),
                    'create_thumbnails' => '1',
                ]];
            });

        $prefixFilesystem = static::createStub(PrefixFilesystem::class);
        $prefixFilesystem->method('publicUrl')->willReturn('http://localhost:8000');

        return new RemoteThumbnailLoader(
            new MediaUrlGenerator(new Filesystem(new InMemoryFilesystemAdapter(), ['public_url' => 'http://localhost:8000'])),
            $connection,
            $prefixFilesystem,
            new ExtensionDispatcher(new EventDispatcher()),
            new StaticSystemConfigService([RemoteThumbnailLoader::CONFIG_PREFER_STORED_THUMBNAILS => $preferStoredThumbnails]),
            '{mediaUrl}/{mediaPath}?width={width}'
        );
    }

    private function createMedia(string $id, string $path, ?string $mediaFolderId): PartialEntity
    {
        return (new PartialEntity())->assign([
            'id' => $id,
            'path' => $path,
            'mediaFolderId' => $mediaFolderId,
            'private' => false,
        ]);
    }

    private function getThumbnails(PartialEntity $media): MediaThumbnailCollection
    {
        $thumbnails = $media->get('thumbnails');
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);

        return $thumbnails;
    }
}
