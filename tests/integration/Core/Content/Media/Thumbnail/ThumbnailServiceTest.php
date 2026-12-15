<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media\Thumbnail;

use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderEntity;
use Shopware\Core\Content\Media\Aggregate\MediaFolderConfiguration\MediaFolderConfigurationEntity;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnailSize\MediaThumbnailSizeCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnailSize\MediaThumbnailSizeEntity;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaType\DocumentType;
use Shopware\Core\Content\Media\MediaType\ImageType;
use Shopware\Core\Content\Media\MediaType\MediaType;
use Shopware\Core\Content\Media\Subscriber\MediaDeletionSubscriber;
use Shopware\Core\Content\Media\Thumbnail\ThumbnailService;
use Shopware\Core\Content\Test\Media\MediaFixtures;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('discovery')]
class ThumbnailServiceTest extends TestCase
{
    use IntegrationTestBehaviour;
    use MediaFixtures;
    use QueueTestBehaviour;

    private Context $context;

    private ThumbnailService $thumbnailService;

    /**
     * @var EntityRepository<MediaCollection>
     */
    private EntityRepository $mediaRepository;

    /**
     * @var EntityRepository<MediaThumbnailCollection>
     */
    private EntityRepository $thumbnailRepository;

    private bool $remoteThumbnailsEnable = false;

    protected function setUp(): void
    {
        $this->mediaRepository = static::getContainer()->get('media.repository');
        $this->thumbnailRepository = static::getContainer()->get('media_thumbnail.repository');
        $this->context = Context::createDefaultContext();
        $this->remoteThumbnailsEnable = static::getContainer()->getParameter('shopware.media.remote_thumbnails.enable');

        $this->thumbnailService = static::getContainer()->get(ThumbnailService::class);
    }

    public function testThumbnailGeneration(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPngWithFolder();

        $filePath = $media->getPath();
        $resource = fopen(__DIR__ . '/../fixtures/shopware-logo.png', 'r');

        \assert($resource !== false);
        $this->getPublicFilesystem()->writeStream($filePath, $resource);

        $this->thumbnailService->updateThumbnails(
            $media,
            $this->context,
            false
        );

        $this->runWorker();

        $searchCriteria = new Criteria();
        $searchCriteria->setLimit(1);
        $searchCriteria->addFilter(new EqualsFilter('media.id', $media->getId()));
        $searchCriteria->addAssociation('mediaFolder.configuration.mediaThumbnailSizes');

        $mediaResult = $this->mediaRepository->search($searchCriteria, $this->context);

        $updatedMedia = $mediaResult->getEntities()->first();
        static::assertInstanceOf(MediaEntity::class, $updatedMedia);

        $thumbnails = $updatedMedia->getThumbnails();
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertCount(2, $thumbnails);

        $folder = $updatedMedia->getMediaFolder();
        static::assertInstanceOf(MediaFolderEntity::class, $folder);
        static::assertInstanceOf(MediaFolderConfigurationEntity::class, $folder->getConfiguration());

        $sizes = $folder->getConfiguration()->getMediaThumbnailSizes();
        static::assertInstanceOf(MediaThumbnailSizeCollection::class, $sizes);

        foreach ($thumbnails as $thumbnail) {
            $thumbnailPath = $thumbnail->getPath();

            $filtered = $sizes->filter(
                static fn (MediaThumbnailSizeEntity $size): bool => $size->getId() === $thumbnail->getMediaThumbnailSizeId()
            );

            static::assertCount(1, $filtered);
            static::assertTrue($this->getPublicFilesystem()->has($thumbnailPath));
        }
    }

    #[DataProvider('thumbnailGenerationMethods')]
    public function testThumbnailWritesNotifyMediaWithoutDisablingIndexing(bool $batch): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPngWithFolder();
        $this->getPublicFilesystem()->write($media->getPath(), (new Filesystem())->readFile(__DIR__ . '/../fixtures/shopware-logo.png'));

        $writes = [];
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            EntityWrittenContainerEvent::class,
            static function (EntityWrittenContainerEvent $event) use (&$writes): void {
                if ($event->getPrimaryKeys('media_thumbnail') === []) {
                    return;
                }

                $writes[] = [
                    'mediaIds' => $event->getPrimaryKeys('media'),
                    'indexingDisabled' => $event->getContext()->hasState(EntityIndexerRegistry::DISABLE_INDEXING),
                ];
            }
        );

        if ($batch) {
            $this->thumbnailService->generate(new MediaCollection([$media]), $this->context);
        } else {
            $this->thumbnailService->updateThumbnails($media, $this->context, false);
        }

        static::assertNotSame([], $writes);
        foreach ($writes as $write) {
            static::assertSame([$media->getId()], $write['mediaIds']);
            static::assertFalse($write['indexingDisabled']);
        }
        static::assertFalse($this->context->hasState(EntityIndexerRegistry::DISABLE_INDEXING));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function thumbnailGenerationMethods(): iterable
    {
        yield 'batch generation' => [true];
        yield 'single media update' => [false];
    }

    public function testGeneratorThrowsExceptionIfFileDoesNotExist(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPngWithFolder();

        $this->expectException(UnableToReadFile::class);
        $this->thumbnailService->updateThumbnails(
            $media,
            $this->context,
            false
        );
    }

    public function testGeneratorThrowsExceptionIfFileIsNoImage(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPngWithFolder();

        $filePath = $media->getPath();

        $this->getPublicFilesystem()->write($filePath, 'this is the content of the file, which is not a image');

        $this->expectExceptionObject(MediaException::thumbnailNotSupported($media->getId()));
        $this->thumbnailService->updateThumbnails(
            $media,
            $this->context,
            false
        );
    }

    public function testItUsesOriginalImageIfItsSmallerThanGeneratedThumbnail(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getJpgWithFolder();

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('mediaFolder.configuration.mediaThumbnailSizes');
        /** @var MediaEntity $media */
        $media = $this->mediaRepository->search($criteria, $this->context)->getEntities()->get($media->getId());

        static::assertInstanceOf(MediaFolderEntity::class, $media->getMediaFolder());
        static::assertInstanceOf(MediaFolderConfigurationEntity::class, $media->getMediaFolder()->getConfiguration());

        $media->getMediaFolder()->getConfiguration()->setMediaThumbnailSizes(
            new MediaThumbnailSizeCollection([
                (new MediaThumbnailSizeEntity())->assign([
                    // Use a dummy existing thumbnail size ID to prevent foreign key constraint violation
                    'id' => $this->thumbnailSize200Id,
                    'width' => 1530,
                    'height' => 1530,
                ]),
            ])
        );
        $media->getMediaFolder()->getConfiguration()->setThumbnailQuality(100);

        $filePath = $media->getPath();
        $resource = fopen(__DIR__ . '/../fixtures/shopware_optimized.jpg', 'r');
        \assert($resource !== false);
        $this->getPublicFilesystem()->writeStream($filePath, $resource);

        $this->thumbnailService->updateThumbnails(
            $media,
            $this->context,
            false
        );

        $this->runWorker();

        /** @var MediaEntity $updatedMedia */
        $updatedMedia = $this->mediaRepository->search(new Criteria([$media->getId()]), $this->context)->getEntities()->get($media->getId());

        $thumbnails = $updatedMedia->getThumbnails();
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertCount(1, $thumbnails);

        $thumbnail = $thumbnails->first();
        static::assertInstanceOf(MediaThumbnailEntity::class, $thumbnail);

        $thumbnailPath = $thumbnail->getPath();

        static::assertTrue($this->getPublicFilesystem()->has($thumbnailPath));

        $originalSize = $this->getPublicFilesystem()->fileSize($filePath);
        $thumbnailSize = $this->getPublicFilesystem()->fileSize($thumbnailPath);
        static::assertLessThanOrEqual($originalSize, $thumbnailSize);
    }

    public function testItUsesFolderConfigGenerateThumbnails(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getJpgWithFolderWithoutThumbnails();

        $filePath = $media->getPath();
        $resource = fopen(__DIR__ . '/../fixtures/shopware.jpg', 'r');
        static::assertNotFalse($resource);

        $this->getPublicFilesystem()->writeStream($filePath, $resource);

        $this->thumbnailService->updateThumbnails($media, $this->context, false);

        /** @var MediaEntity $updatedMedia */
        $updatedMedia = $this->mediaRepository->search(new Criteria([$media->getId()]), $this->context)->getEntities()->get($media->getId());

        $thumbnails = $updatedMedia->getThumbnails();
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertCount(0, $thumbnails);
    }

    public function testDeleteThumbnailsWithSavedThumbnails(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $mediaId = Uuid::randomHex();
        $mediaExtension = 'png';

        $this->mediaRepository->create(
            [
                [
                    'id' => $mediaId,
                    'name' => 'media without thumbnails',
                    'fileExtension' => $mediaExtension,
                    'mimeType' => 'image/png',
                    'path' => 'foo/media_without_thumbnails.png',
                    'fileName' => $mediaId . '-' . (new \DateTime())->getTimestamp(),
                    'thumbnails' => [
                        [
                            'width' => 100,
                            'height' => 100,
                            'path' => 'foo/thumb_100x100.png',
                            'highDpi' => false,
                            'mediaThumbnailSize' => [
                                'width' => 100,
                                'height' => 100,
                            ],
                        ],
                        [
                            'width' => 300,
                            'height' => 300,
                            'path' => 'foo/thumb_300x300.png',
                            'highDpi' => true,
                            'mediaThumbnailSize' => [
                                'width' => 300,
                                'height' => 300,
                            ],
                        ],
                    ],
                ],
            ],
            $this->context
        );

        $media = $this->mediaRepository->search(new Criteria([$mediaId]), $this->context)->getEntities()->get($mediaId);
        static::assertInstanceOf(MediaEntity::class, $media);

        $mediaUrl = $media->getPath();

        static::assertInstanceOf(MediaThumbnailCollection::class, $media->getThumbnails());
        static::assertCount(2, $media->getThumbnails());

        $this->getPublicFilesystem()->write($mediaUrl, 'test content');

        $thumbnailUrls = [];
        foreach ($media->getThumbnails() as $thumbnail) {
            $thumbnailUrl = $thumbnail->getPath();
            $this->getPublicFilesystem()->write($thumbnailUrl, 'test content');
            $thumbnailUrls[] = $thumbnailUrl;
        }

        $this->thumbnailService->deleteThumbnails($media, $this->context);

        $this->runWorker();

        // refresh entity
        $media = $this->mediaRepository->search(new Criteria([$mediaId]), $this->context)->getEntities()->get($mediaId);

        static::assertInstanceOf(MediaEntity::class, $media);
        $thumbnails = $media->getThumbnails();
        static::assertNotNull($thumbnails);
        static::assertCount(0, $thumbnails);
        static::assertTrue($this->getPublicFilesystem()->has($mediaUrl));
        foreach ($thumbnailUrls as $thumbnailUrl) {
            static::assertFalse($this->getPublicFilesystem()->has($thumbnailUrl));
        }
    }

    public function testThumbnailGenerationThrowsExceptionIfFileTypeIsNotImage(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPng();
        $media->setMediaType(new DocumentType());

        static::assertSame(0, $this->thumbnailService->updateThumbnails(
            $media,
            $this->context,
            false
        ));
    }

    public function testThumbnailGenerationThrowsExceptionIfFileIsVectorGraphic(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPng();
        static::assertInstanceOf(MediaType::class, $media->getMediaType());
        $media->getMediaType()->addFlag(ImageType::VECTOR_GRAPHIC);

        static::assertSame(0, $this->thumbnailService->updateThumbnails($media, $this->context, false));
    }

    public function testThumbnailGenerationThrowsExceptionIfFileIsAnimated(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPng();
        static::assertInstanceOf(MediaType::class, $media->getMediaType());
        $media->getMediaType()->addFlag(ImageType::ANIMATED);

        static::assertSame(0, $this->thumbnailService->updateThumbnails($media, $this->context, false));
    }

    public function testGenerateThumbnails(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPngWithFolder();

        $this->thumbnailRepository->create([
            [
                'mediaId' => $media->getId(),
                'width' => 987,
                'height' => 987,
                'mediaThumbnailSize' => [
                    'width' => 987,
                    'height' => 987,
                ],
            ],
            [
                'mediaId' => $media->getId(),
                'width' => 150,
                'height' => 150,
                'mediaThumbnailSizeId' => $this->thumbnailSize150Id,
            ],
        ], $this->context);

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('thumbnails');
        $criteria->addAssociation('mediaFolder.configuration.mediaThumbnailSizes');

        $media = $this->mediaRepository->search($criteria, $this->context)->getEntities()->get($media->getId());
        static::assertInstanceOf(MediaEntity::class, $media);

        $resource = fopen(__DIR__ . '/../fixtures/shopware-logo.png', 'r');
        \assert($resource !== false);

        $url = $media->getPath();

        $this->getPublicFilesystem()->writeStream($url, $resource);

        $this->thumbnailService->generate(new MediaCollection([$media]), $this->context);

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('thumbnails');

        $media = $this->mediaRepository
            ->search($criteria, $this->context)
            ->getEntities()
            ->get($media->getId());

        static::assertInstanceOf(MediaEntity::class, $media);

        $thumbnails = $media->getThumbnails();

        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertCount(2, $thumbnails);

        // Keep aspect ratio is true so the width and height can differ from the media thumbnail size configuration
        $filteredThumbnails = $thumbnails->filter(static fn (MediaThumbnailEntity $thumbnail): bool => ($thumbnail->getWidth() === 300 && $thumbnail->getHeight() === 160)
            || ($thumbnail->getWidth() === 150 && $thumbnail->getHeight() === 80));

        static::assertCount(2, $filteredThumbnails);

        foreach ($filteredThumbnails as $thumbnail) {
            static::assertTrue(
                $this->getPublicFilesystem()->has($thumbnail->getPath()),
                'Thumbnail: ' . $thumbnail->getPath() . ' does not exist'
            );
        }
    }

    public function testGenerateThumbnailsWithSmallerImageSizeThanThumbnailSize(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPngWithFolderHugeThumbnails();

        $this->thumbnailRepository->create([
            [
                'mediaId' => $media->getId(),
                'width' => 150,
                'height' => 150,
                'mediaThumbnailSize' => [
                    'width' => 150,
                    'height' => 150,
                ],
            ],
            [
                'mediaId' => $media->getId(),
                'width' => 300,
                'height' => 300,
                'mediaThumbnailSize' => [
                    'width' => 300,
                    'height' => 300,
                ],
            ],
        ], $this->context);

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('thumbnails');
        $criteria->addAssociation('mediaFolder.configuration.mediaThumbnailSizes');

        $media = $this->mediaRepository->search($criteria, $this->context)->getEntities()->get($media->getId());

        static::assertInstanceOf(MediaEntity::class, $media);

        $resource = fopen(__DIR__ . '/../fixtures/shopware-logo.png', 'r');
        \assert($resource !== false);

        $url = $media->getPath();
        $this->getPublicFilesystem()->writeStream($url, $resource);

        $this->thumbnailService->generate(new MediaCollection([$media]), $this->context);

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('thumbnails');

        $media = $this->mediaRepository
            ->search($criteria, $this->context)
            ->getEntities()
            ->get($media->getId());

        static::assertInstanceOf(MediaEntity::class, $media);

        $thumbnails = $media->getThumbnails();

        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertCount(2, $thumbnails);

        foreach ($thumbnails as $thumbnail) {
            $path = $thumbnail->getPath();
            static::assertTrue(
                $this->getPublicFilesystem()->has($path),
                'Thumbnail: ' . $path . ' does not exist'
            );

            $fileContents = $this->getPublicFilesystem()->read($path);
            $result = getimagesizefromstring($fileContents);

            static::assertIsArray($result);
            static::assertSame(499, $result[0]);
            static::assertSame(266, $result[1]);
        }
    }

    public function testGenerateThumbnailsWithSkipDeleteMessage(): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPngWithFolder();

        $this->thumbnailRepository->create([
            [
                'mediaId' => $media->getId(),
                'width' => 987,
                'height' => 987,
                'mediaThumbnailSize' => [
                    'width' => 987,
                    'height' => 987,
                ],
            ],
            [
                'mediaId' => $media->getId(),
                'width' => 150,
                'height' => 150,
                'mediaThumbnailSizeId' => $this->thumbnailSize150Id,
            ],
        ], $this->context);

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('thumbnails');
        $criteria->addAssociation('mediaFolder.configuration.mediaThumbnailSizes');

        $media = $this->mediaRepository->search($criteria, $this->context)->getEntities()->get($media->getId());

        static::assertInstanceOf(MediaEntity::class, $media);

        $resource = fopen(__DIR__ . '/../fixtures/shopware-logo.png', 'r');
        \assert($resource !== false);

        $url = $media->getPath();

        $this->getPublicFilesystem()->writeStream($url, $resource);

        $thumbnailService = static::getContainer()->get(ThumbnailService::class);

        $thumbnailService->generate(new MediaCollection([$media]), $this->context);

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('thumbnails');

        $media = $this->mediaRepository
            ->search($criteria, $this->context)
            ->getEntities()
            ->get($media->getId());

        static::assertInstanceOf(MediaEntity::class, $media);

        $thumbnails = $media->getThumbnails();

        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertCount(2, $thumbnails);

        // Keep aspect ratio is true so the width and height can differ from the media thumbnail size configuration
        $filteredThumbnails = $thumbnails->filter(static fn (MediaThumbnailEntity $thumbnail): bool => ($thumbnail->getWidth() === 300 && $thumbnail->getHeight() === 160)
            || ($thumbnail->getWidth() === 150 && $thumbnail->getHeight() === 80));

        static::assertCount(2, $filteredThumbnails);

        foreach ($filteredThumbnails as $thumbnail) {
            $path = $thumbnail->getPath();
            static::assertTrue(
                $this->getPublicFilesystem()->has($path),
                'Thumbnail: ' . $path . ' does not exist'
            );
        }
    }

    /**
     * @return iterable<array<bool>>
     */
    public static function strictModeConditionsProvider(): iterable
    {
        yield 'strict mode conditions true' => [true];
        yield 'strict mode conditions false' => [false];
    }

    #[DataProvider('strictModeConditionsProvider')]
    public function testUpdateThumbnailStrictMode(bool $strict): void
    {
        if ($this->remoteThumbnailsEnable) {
            static::markTestSkipped('Remote thumbnails is enabled. Skipping thumbnail generation test.');
        }

        $this->setFixtureContext($this->context);
        $media = $this->getPngWithFolder();

        $this->thumbnailRepository->create([
            [
                'mediaId' => $media->getId(),
                'width' => 200,
                'height' => 200,
                'mediaThumbnailSizeId' => $this->thumbnailSize200Id,
            ],
        ], $this->context);

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('thumbnails');
        $criteria->addAssociation('mediaFolder.configuration.mediaThumbnailSizes');

        $media = $this->mediaRepository->search($criteria, $this->context)->getEntities()->get($media->getId());

        static::assertInstanceOf(MediaEntity::class, $media);

        $resource = fopen(__DIR__ . '/../fixtures/shopware-logo.png', 'r');
        \assert($resource !== false);

        $location = $media->getPath();

        $this->getPublicFilesystem()->writeStream($location, $resource);

        $this->thumbnailService->generate(new MediaCollection([$media]), $this->context);

        // ensure synchronous file deletion is not set to be able to test updating thumbnails correctly
        $this->context->removeState(MediaDeletionSubscriber::SYNCHRONE_FILE_DELETE);

        $criteria = new Criteria([$media->getId()]);
        $criteria->addAssociation('thumbnails');

        $media = $this->mediaRepository
            ->search($criteria, $this->context)
            ->getEntities()
            ->get($media->getId());

        static::assertInstanceOf(MediaEntity::class, $media);

        $thumbnail = $media->getThumbnails()?->first();

        static::assertInstanceOf(MediaThumbnailEntity::class, $thumbnail);

        $thumbnailPath = $thumbnail->getPath();

        static::assertTrue($this->getPublicFilesystem()->has($thumbnailPath));

        $this->getPublicFilesystem()->delete($thumbnailPath);

        $this->thumbnailService->updateThumbnails($media, $this->context, $strict);

        if ($strict) {
            static::assertTrue(
                $this->getPublicFilesystem()->has($thumbnailPath),
                'Thumbnail: ' . $thumbnailPath . ' does not exist, but it should be regenerated when in strict mode.'
            );

            $this->runWorker();

            static::assertTrue(
                $this->getPublicFilesystem()->has($thumbnailPath),
                'Thumbnail: ' . $thumbnailPath . ' should not be deleted asynchronous after regeneration when in strict mode.'
            );
        } else {
            static::assertFalse(
                $this->getPublicFilesystem()->has($thumbnailPath),
                'Thumbnail: ' . $thumbnailPath . ' does exist, but it should not be regenerated when not in strict mode.'
            );
        }
    }

    public function testGenerate(): void
    {
        $ids = new IdsCollection();

        $media = [
            'id' => $ids->get('media'),
            'fileName' => 'shopware-logo.png',
            'fileExtension' => 'png',
            'createdAt' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ];

        static::getContainer()->get('media.repository')
            ->upsert([$media], Context::createDefaultContext());

        $media = static::getContainer()->get('media.repository')
            ->search(new Criteria([$ids->get('media')]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        static::assertInstanceOf(MediaEntity::class, $media);

        $resource = fopen(__DIR__ . '/../fixtures/shopware-logo.png', 'r');
        \assert($resource !== false);

        $this->getFilesystem('shopware.filesystem.public')->writeStream($media->getPath(), $resource);
    }
}
