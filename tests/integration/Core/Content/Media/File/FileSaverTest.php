<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media\File;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\AiOrigin\AiOriginDetector;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOrigin;
use Shopware\Core\Content\Media\Core\Application\AbstractMediaPathStrategy;
use Shopware\Core\Content\Media\Core\Application\MediaLocationBuilder;
use Shopware\Core\Content\Media\Core\Event\UpdateMediaPathEvent;
use Shopware\Core\Content\Media\Core\Event\UpdateThumbnailPathEvent;
use Shopware\Core\Content\Media\DataAbstractionLayer\MediaIndexer;
use Shopware\Core\Content\Media\DataAbstractionLayer\MediaIndexingMessage;
use Shopware\Core\Content\Media\Event\MediaFileExtensionWhitelistEvent;
use Shopware\Core\Content\Media\File\FileContentValidationStrategy;
use Shopware\Core\Content\Media\File\FileSaver;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\Metadata\MetadataLoader;
use Shopware\Core\Content\Media\TypeDetector\TypeDetector;
use Shopware\Core\Content\Media\Upload\MediaFileCleanupService;
use Shopware\Core\Content\Media\Upload\MediaFileExtensionValidator;
use Shopware\Core\Content\Test\Media\MediaFixtures;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('discovery')]
class FileSaverTest extends TestCase
{
    use IntegrationTestBehaviour;
    use MediaFixtures;

    final public const TEST_IMAGE = __DIR__ . '/../fixtures/shopware-logo.png';
    final public const TEST_SCRIPT_FILE = __DIR__ . '/../fixtures/test.php';
    private const SAFE_SVG = <<<'SVG'
<?xml version="1.0" encoding="UTF-8"?>
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">
    <rect width="10" height="10" fill="#000"/>
</svg>
SVG;
    private const UNSAFE_SVG = <<<'SVG'
<?xml version="1.0" encoding="UTF-8"?>
<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)">
    <text x="0" y="10">Hello</text>
</svg>
SVG;

    /**
     * @var EntityRepository<MediaCollection>
     */
    private EntityRepository $mediaRepository;

    private FileSaver $fileSaver;

    protected function setUp(): void
    {
        $this->mediaRepository = static::getContainer()->get('media.repository');
        $this->fileSaver = static::getContainer()->get(FileSaver::class);
    }

    public function testPersistFileToMediaHappyPathForInitialUpload(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_IMAGE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/png', 'png', $fileSize);

        $mediaId = Uuid::randomHex();

        $context = Context::createDefaultContext();

        $this->mediaRepository->create(
            [
                [
                    'id' => $mediaId,
                ],
            ],
            $context
        );

        try {
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                'test-file',
                $mediaId,
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }

        $media = $this->mediaRepository->search(new Criteria([$mediaId]), $context)->getEntities()->get($mediaId);
        static::assertInstanceOf(MediaEntity::class, $media);

        $path = $media->getPath();
        static::assertTrue($this->getPublicFilesystem()->has($path));
        static::assertNull($media->getAiOrigin());
    }

    public function testPersistFileToMediaMarksAiGeneratedImage(): void
    {
        $xmp = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" Iptc4xmpExt:DigitalSourceType="http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia"/>'
            . '</rdf:RDF></x:xmpmeta>';
        $chunk = "XML:com.adobe.xmp\0\0\0\0\0" . $xmp;

        $png = (string) file_get_contents(self::TEST_IMAGE);
        $png = substr($png, 0, -12) . pack('N', \strlen($chunk)) . 'iTXt' . $chunk . pack('N', crc32('iTXt' . $chunk)) . substr($png, -12);

        $filesystem = new Filesystem();
        $tempFile = $filesystem->tempnam(sys_get_temp_dir(), '');
        $filesystem->dumpFile($tempFile, $png);

        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $this->mediaRepository->create([['id' => $mediaId]], $context);

        try {
            $this->fileSaver->persistFileToMedia(new MediaFile($tempFile, 'image/png', 'png', \strlen($png)), 'ai-generated', $mediaId, $context);
        } finally {
            $filesystem->remove($tempFile);
        }

        $media = $this->mediaRepository->search(new Criteria([$mediaId]), $context)->getEntities()->get($mediaId);
        static::assertInstanceOf(MediaEntity::class, $media);
        static::assertSame(MediaAiOrigin::Generated, $media->getAiOrigin());
    }

    public function testAFailingAiOriginDetectionNeverDisturbsTheSave(): void
    {
        $aiOriginDetector = static::createStub(AiOriginDetector::class);
        $aiOriginDetector->method('detect')->willReturnCallback(static function ($stream): never {
            stream_get_contents($stream);

            throw new \RuntimeException('detection failed');
        });

        $fileSaver = new FileSaver(
            $this->mediaRepository,
            static::getContainer()->get('shopware.filesystem.public'),
            static::getContainer()->get('shopware.filesystem.private'),
            static::getContainer()->get(FileContentValidationStrategy::class),
            static::getContainer()->get(MetadataLoader::class),
            $aiOriginDetector,
            static::getContainer()->get(TypeDetector::class),
            static::getContainer()->get('event_dispatcher'),
            static::getContainer()->get(MediaLocationBuilder::class),
            static::getContainer()->get(AbstractMediaPathStrategy::class),
            static::getContainer()->get(MediaFileCleanupService::class),
            static::getContainer()->get(MediaFileExtensionValidator::class),
            new NativeClock()
        );

        $png = (string) file_get_contents(self::TEST_IMAGE);
        $filesystem = new Filesystem();
        $tempFile = $filesystem->tempnam(sys_get_temp_dir(), '');
        $filesystem->dumpFile($tempFile, $png);

        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $this->mediaRepository->create([['id' => $mediaId]], $context);

        try {
            $fileSaver->persistFileToMedia(new MediaFile($tempFile, 'image/png', 'png', \strlen($png)), 'detection-failed', $mediaId, $context);
        } finally {
            $filesystem->remove($tempFile);
        }

        $media = $this->mediaRepository->search(new Criteria([$mediaId]), $context)->getEntities()->get($mediaId);
        static::assertInstanceOf(MediaEntity::class, $media);
        static::assertNull($media->getAiOrigin());
        static::assertSame($png, $this->getPublicFilesystem()->read($media->getPath()));
    }

    public function testPersistSafeSvgToMedia(): void
    {
        $filesystem = new Filesystem();
        $tempFile = $filesystem->tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        $filesystem->dumpFile($tempFile, self::SAFE_SVG);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/svg+xml', 'svg', $fileSize);

        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $this->mediaRepository->create([['id' => $mediaId]], $context);

        try {
            $this->fileSaver->persistFileToMedia($mediaFile, 'safe-svg', $mediaId, $context);
        } finally {
            $filesystem->remove($tempFile);
        }

        $media = $this->mediaRepository->search(new Criteria([$mediaId]), $context)->getEntities()->get($mediaId);
        static::assertInstanceOf(MediaEntity::class, $media);
        static::assertTrue($this->getPublicFilesystem()->has($media->getPath()));
    }

    public function testPersistUnsafeSvgToMediaThrowsException(): void
    {
        $filesystem = new Filesystem();
        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        $filesystem->dumpFile($tempFile, self::UNSAFE_SVG);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/svg+xml', 'svg', $fileSize);

        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $this->mediaRepository->create([['id' => $mediaId]], $context);

        try {
            $this->expectExceptionObject(MediaException::invalidFile(
                'SVG files with active content are not allowed.'
                . \PHP_EOL . 'Event handler attributes not allowed: onload'
                . \PHP_EOL . 'Attributes not allowed: onload'
            ));

            $this->fileSaver->persistFileToMedia($mediaFile, 'unsafe-svg', $mediaId, $context);
        } finally {
            $filesystem->remove($tempFile);
        }
    }

    public function testPersistFileWithUpperCaseExtension(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_IMAGE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/png', 'PNG', $fileSize);

        $mediaId = Uuid::randomHex();

        $context = Context::createDefaultContext();

        $this->mediaRepository->create(
            [
                [
                    'id' => $mediaId,
                ],
            ],
            $context
        );

        try {
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                'test-file',
                $mediaId,
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }

        $media = $this->mediaRepository->search(new Criteria([$mediaId]), $context)->getEntities()->get($mediaId);
        static::assertInstanceOf(MediaEntity::class, $media);

        $path = $media->getPath();

        static::assertTrue($this->getPublicFilesystem()->has($path));
    }

    public function testPersistFileToMediaRemovesOldFile(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_IMAGE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/png', 'png', $fileSize);

        $context = Context::createDefaultContext();

        $this->setFixtureContext($context);
        $media = $this->getTxt();

        $oldMediaFilePath = $media->getPath();
        $this->getPublicFilesystem()->write($oldMediaFilePath, 'Some ');

        static::assertIsString($media->getFileName());

        try {
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                $media->getFileName(),
                $media->getId(),
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }
        $media = $this->mediaRepository->search(new Criteria([$media->getId()]), $context)->getEntities()->get($media->getId());
        static::assertInstanceOf(MediaEntity::class, $media);

        $path = $media->getPath();

        static::assertNotSame($oldMediaFilePath, $path);
        static::assertTrue($this->getPublicFilesystem()->has($path));
    }

    public function testPersistFileToMediaForMediaTypeWithoutThumbs(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(__DIR__ . '/../fixtures/reader.doc', $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'application/doc', 'doc', $fileSize);

        $mediaId = Uuid::randomHex();

        $context = Context::createDefaultContext();

        $this->mediaRepository->create(
            [
                [
                    'id' => $mediaId,
                ],
            ],
            $context
        );

        try {
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                'test-file',
                $mediaId,
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }

        $media = $this->mediaRepository->search(new Criteria([$mediaId]), $context)->getEntities()->get($mediaId);
        static::assertInstanceOf(MediaEntity::class, $media);

        $path = $media->getPath();
        static::assertTrue($this->getPublicFilesystem()->has($path));
    }

    public function testPersistFileToMediaDoesNotAddSuffixOnReplacement(): void
    {
        $context = Context::createDefaultContext();

        $this->setFixtureContext($context);
        $png = $this->getPng();

        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_IMAGE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/png', 'png', $fileSize);

        $pathName = $png->getPath();

        $resource = fopen($tempFile, 'r');
        static::assertIsResource($resource);
        $this->getPublicFilesystem()->writeStream($pathName, $resource);

        static::assertIsString($png->getFileName());
        static::assertNotSame('', $png->getFileName());

        try {
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                $png->getFileName(),
                $png->getId(),
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }

        $updatedMedia = $this->mediaRepository->search(new Criteria([$png->getId()]), $context)->getEntities()->get($png->getId());
        static::assertInstanceOf(MediaEntity::class, $updatedMedia);
        static::assertIsString($updatedMedia->getFileName());
        static::assertStringEndsWith($png->getFileName(), $updatedMedia->getFileName());
    }

    public function testPersistFileToMediaThrowsExceptionOnDuplicateFileName(): void
    {
        $context = Context::createDefaultContext();

        $this->setFixtureContext($context);
        $png = $this->getPng();

        $newMediaId = Uuid::randomHex();
        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_IMAGE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/png', 'png', $fileSize);

        $this->expectExceptionObject(MediaException::duplicatedMediaFileName('pngFileWithExtension', 'png'));

        try {
            $this->mediaRepository->create(
                [
                    [
                        'id' => $newMediaId,
                    ],
                ],
                $context
            );

            static::assertIsString($png->getFileName());
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                $png->getFileName(),
                $newMediaId,
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }
    }

    public function testPersistFileToMediaAcceptsSameNameWithDifferentExtension(): void
    {
        $context = Context::createDefaultContext();

        $this->setFixtureContext($context);
        $jpg = $this->getJpg();

        $newMediaId = Uuid::randomHex();
        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_IMAGE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/png', 'png', $fileSize);

        try {
            $this->mediaRepository->create(
                [
                    [
                        'id' => $newMediaId,
                    ],
                ],
                $context
            );

            static::assertIsString($jpg->getFileName());
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                $jpg->getFileName(),
                $newMediaId,
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }

        $media = $this->mediaRepository->search(new Criteria([$newMediaId]), $context)->getEntities()->get($newMediaId);
        static::assertInstanceOf(MediaEntity::class, $media);

        $path = $media->getPath();
        static::assertTrue($this->getPublicFilesystem()->has($path));
    }

    public function testPersistFileToMediaThrowsExceptionWithMoreThan255Characters(): void
    {
        $name = str_repeat('a', 256);
        $context = Context::createDefaultContext();

        $this->setFixtureContext($context);
        $png = $this->getPng();

        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_IMAGE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/png', 'png', $fileSize);

        $path = $png->getPath();
        $this->getPublicFilesystem()->write($path, 'some content');

        $this->expectExceptionObject(MediaException::fileNameTooLong(255));

        $this->fileSaver->persistFileToMedia(
            $mediaFile,
            $name,
            $png->getId(),
            $context
        );
    }

    public function testRenameMediaThrowsExceptionIfMediaDoesNotExist(): void
    {
        $id = Uuid::randomHex();
        $this->expectExceptionObject(MediaException::mediaNotFound($id));

        $context = Context::createDefaultContext();
        $this->fileSaver->renameMedia($id, 'new file destination', $context);
    }

    public function testRenameMediaThrowsExceptionIfMediaHasNoFileAttached(): void
    {
        $id = Uuid::randomHex();

        $this->expectExceptionObject(MediaException::missingFile($id));

        $context = Context::createDefaultContext();

        $this->mediaRepository->create([
            [
                'id' => $id,
            ],
        ], $context);

        $this->fileSaver->renameMedia($id, 'new destination', $context);
    }

    public function testRenameMediaThrowsExceptionIfFileNameAlreadyExists(): void
    {
        $context = Context::createDefaultContext();

        $ids = new IdsCollection();

        $data = [
            [
                'id' => $ids->get('png'),
                'fileName' => 'original_media',
                'fileExtension' => 'png',
                'path' => 'media/original_media.png',
            ],
            [
                'id' => $ids->get('old'),
                'fileName' => 'another_media',
                'fileExtension' => 'png',
                'path' => 'media/another_media.png',
            ],
        ];

        $this->mediaRepository->create($data, $context);

        $this->expectExceptionObject(MediaException::duplicatedMediaFileName('original_media', 'png'));

        $this->fileSaver->renameMedia($ids->get('old'), 'original_media', $context);
    }

    public function testRenameMediaForNewExtensionWorksWithSameName(): void
    {
        $context = Context::createDefaultContext();

        $ids = new IdsCollection();

        $data = [
            [
                'id' => $ids->get('png'),
                'fileName' => 'renamePNG',
                'fileExtension' => 'png',
                'mimeType' => 'image/png',
                'fileSize' => 1024,
            ],
            [
                'id' => $ids->get('txt'),
                'fileName' => 'txtFile',
                'fileExtension' => 'txt',
                'mimeType' => 'txt',
                'fileSize' => 1024,
            ],
        ];

        $this->mediaRepository->create($data, $context);

        $png = $this->mediaRepository
            ->search(new Criteria([$ids->get('png')]), $context)->getEntities()
            ->get($ids->get('png'));

        static::assertInstanceOf(MediaEntity::class, $png);
        $this->getPublicFilesystem()->write($png->getPath(), 'test file content');

        $this->fileSaver->renameMedia($ids->get('png'), 'txtFile', $context);

        $updatedMedia = $this->mediaRepository
            ->search(new Criteria([$ids->get('png')]), $context)->getEntities()
            ->get($ids->get('png'));

        static::assertInstanceOf(MediaEntity::class, $updatedMedia);

        static::assertTrue($this->getPublicFilesystem()->has($updatedMedia->getPath()));
        static::assertFalse($this->getPublicFilesystem()->has('media/rename_png.png'));
    }

    public function testRenameMediaDoesSkipIfOldFileNameEqualsNewOne(): void
    {
        $context = Context::createDefaultContext();

        $ids = new IdsCollection();

        $data = [
            'id' => $ids->get('png'),
            'fileName' => 'skip_with_same_name',
            'fileExtension' => 'png',
            'path' => 'media/skip_with_same_name.png',
        ];

        $this->mediaRepository->create([$data], $context);

        $this->getPublicFilesystem()->write('media/skip_with_same_name.png', 'test file content');

        $this->fileSaver->renameMedia($ids->get('png'), 'skip_with_same_name', $context);

        static::assertTrue($this->getPublicFilesystem()->has('media/skip_with_same_name.png'));
    }

    public function testRenameMediaRenamesOldFileAndThumbnails(): void
    {
        $context = Context::createDefaultContext();

        $data = [
            'id' => $id = Uuid::randomHex(),
            'fileName' => 'testRenameMediaRenamesOldFileAndThumbnails',
            'fileExtension' => 'png',
            'path' => 'media/test.png',
        ];

        $this->mediaRepository->create([$data], $context);

        $png = $this->mediaRepository->search(new Criteria([$id]), $context)->getEntities()->get($id);
        static::assertInstanceOf(MediaEntity::class, $png);

        $thumbnailId = Uuid::randomHex();
        $this->mediaRepository->update([[
            'id' => $png->getId(),
            'thumbnails' => [
                [
                    'id' => $thumbnailId,
                    'width' => 100,
                    'height' => 100,
                    'highDpi' => false,
                    'mediaThumbnailSize' => [
                        'width' => 100,
                        'height' => 100,
                    ],
                ],
            ],
        ]], $context);

        static::getContainer()->get('event_dispatcher')
            ->dispatch(new UpdateMediaPathEvent([$png->getId()]));

        static::getContainer()->get('event_dispatcher')
            ->dispatch(new UpdateThumbnailPathEvent([$thumbnailId]));

        static::getContainer()->get(MediaIndexer::class)->handle(
            new MediaIndexingMessage([$png->getId()])
        );

        $png = $this->mediaRepository->search(new Criteria([$png->getId()]), $context)->getEntities()->get($png->getId());
        static::assertInstanceOf(MediaEntity::class, $png);

        static::assertNotNull($png->getThumbnails());
        static::assertGreaterThan(0, $png->getThumbnails()->count());

        $oldMediaPath = $png->getPath();

        static::assertNotNull($png->getThumbnails()->first());
        $oldThumbnailPath = $png->getThumbnails()->first()->getPath();

        $this->getPublicFilesystem()->write($oldMediaPath, 'test file content');
        $this->getPublicFilesystem()->write($oldThumbnailPath, 'test file content');

        $this->fileSaver->renameMedia($png->getId(), 'new destination', $context);

        $updatedMedia = $this->mediaRepository->search(new Criteria([$png->getId()]), $context)->getEntities()->get($png->getId());
        static::assertInstanceOf(MediaEntity::class, $updatedMedia);
        static::assertFalse($this->getPublicFilesystem()->has($oldMediaPath));
        static::assertTrue($this->getPublicFilesystem()->has($updatedMedia->getPath()));

        static::assertFalse($this->getPublicFilesystem()->has($oldThumbnailPath));

        static::assertNotNull($updatedMedia->getThumbnails());
        static::assertGreaterThan(0, $updatedMedia->getThumbnails()->count());

        static::assertNotNull($updatedMedia->getThumbnails()->first());
        $location = $updatedMedia->getThumbnails()->first()->getPath();

        static::assertTrue($this->getPublicFilesystem()->has($location));
    }

    public function testRenameMediaRenamesWithMultipleThumbnailsSharingPath(): void
    {
        $context = Context::createDefaultContext();
        $id = Uuid::randomHex();
        $thumbnail1Id = Uuid::randomHex();
        $thumbnail2Id = Uuid::randomHex();

        $data = [
            'id' => $id,
            'fileName' => 'testRenameMediaRenamesOldFileAndThumbnails',
            'fileExtension' => 'png',
            'path' => 'media/test.png',
            'thumbnails' => [
                [
                    'id' => $thumbnail1Id,
                    'width' => 100,
                    'height' => 100,
                    'highDpi' => false,
                    'mediaThumbnailSize' => [
                        'width' => 100,
                        'height' => 100,
                    ],
                ],
                [
                    'id' => $thumbnail2Id,
                    'width' => 100,
                    'height' => 100,
                    'highDpi' => false,
                    'mediaThumbnailSize' => [
                        'width' => 111,
                        'height' => 111,
                    ],
                ],
            ],
        ];

        $this->mediaRepository->create([$data], $context);

        $png = $this->mediaRepository->search(new Criteria([$id]), $context)->getEntities()->get($id);
        static::assertInstanceOf(MediaEntity::class, $png);

        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->dispatch(new UpdateMediaPathEvent([$png->getId()]));
        $dispatcher->dispatch(new UpdateThumbnailPathEvent([$thumbnail1Id]));
        $dispatcher->dispatch(new UpdateThumbnailPathEvent([$thumbnail2Id]));

        static::getContainer()->get(MediaIndexer::class)->handle(new MediaIndexingMessage([$png->getId()]));

        $png = $this->mediaRepository->search(new Criteria([$png->getId()]), $context)->getEntities()->get($png->getId());
        static::assertInstanceOf(MediaEntity::class, $png);

        static::assertNotNull($png->getThumbnails());
        static::assertCount(2, $png->getThumbnails());

        $this->getPublicFilesystem()->write($png->getPath(), 'test file content');

        static::assertNotNull($png->getThumbnails()->first()?->getPath());
        static::assertNotNull($png->getThumbnails()->last()?->getPath());
        static::assertNotSame($png->getThumbnails()->first()->getId(), $png->getThumbnails()->last()->getId());
        static::assertSame($png->getThumbnails()->first()->getPath(), $png->getThumbnails()->last()->getPath());
        $oldThumbnailPath = $png->getThumbnails()->first()->getPath();

        $this->getPublicFilesystem()->write($oldThumbnailPath, 'test file content');

        $this->fileSaver->renameMedia($png->getId(), 'new destination', $context);

        static::assertFalse($this->getPublicFilesystem()->has($oldThumbnailPath));

        $updatedMedia = $this->mediaRepository->search(new Criteria([$png->getId()]), $context)->getEntities()->get($png->getId());

        static::assertNotNull($updatedMedia?->getThumbnails());
        static::assertCount(2, $updatedMedia->getThumbnails());

        static::assertNotNull($updatedMedia->getThumbnails()->first()?->getPath());
        static::assertNotNull($updatedMedia->getThumbnails()->last()?->getPath());
        static::assertNotSame($updatedMedia->getThumbnails()->first()->getId(), $updatedMedia->getThumbnails()->last()->getId());
        static::assertSame($updatedMedia->getThumbnails()->first()->getPath(), $updatedMedia->getThumbnails()->last()->getPath());

        $newThumbnailPath = $updatedMedia->getThumbnails()->first()->getPath();
        static::assertNotSame($oldThumbnailPath, $newThumbnailPath);

        static::assertTrue($this->getPublicFilesystem()->has($newThumbnailPath));
    }

    public function testRenameMediaMakesRollbackOnFailure(): void
    {
        $png = $this->getPng();

        $this->expectExceptionObject(MediaException::couldNotRenameFile($png->getId(), (string) $png->getFileName()));

        $context = Context::createDefaultContext();
        $this->setFixtureContext($context);

        $collection = new MediaCollection([$png]);
        $searchResult = new EntitySearchResult('media', 1, $collection, null, new Criteria(), $context);

        $repositoryMock = $this->createMock(EntityRepository::class);
        $repositoryMock->expects($this->exactly(2))
            ->method('search')
            ->willReturn($searchResult);

        $repositoryMock->expects($this->once())
            ->method('update')
            ->willThrowException(new \Exception());

        $fileSaverWithFailingRepository = new FileSaver(
            $repositoryMock,
            static::getContainer()->get('shopware.filesystem.public'),
            static::getContainer()->get('shopware.filesystem.private'),
            static::getContainer()->get(FileContentValidationStrategy::class),
            static::getContainer()->get(MetadataLoader::class),
            static::getContainer()->get(AiOriginDetector::class),
            static::getContainer()->get(TypeDetector::class),
            static::getContainer()->get('event_dispatcher'),
            static::getContainer()->get(MediaLocationBuilder::class),
            static::getContainer()->get(AbstractMediaPathStrategy::class),
            static::getContainer()->get(MediaFileCleanupService::class),
            static::getContainer()->get(MediaFileExtensionValidator::class),
            new NativeClock()
        );

        $mediaPath = $png->getPath();
        $this->getPublicFilesystem()->write($mediaPath, 'test file');

        try {
            $fileSaverWithFailingRepository->renameMedia($png->getId(), 'new file name', $context);
        } finally {
            $updatedMedia = $this->mediaRepository->search(new Criteria([$png->getId()]), $context)->getEntities()->get($png->getId());

            static::assertInstanceOf(MediaEntity::class, $updatedMedia);
            static::assertSame($png->getFileName(), $updatedMedia->getFileName());
            static::assertTrue($this->getPublicFilesystem()->has($mediaPath));
        }
    }

    public function testMaliciousFileExtension(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_SCRIPT_FILE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'text/plain', 'php', $fileSize);

        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $this->expectExceptionObject(MediaException::fileExtensionNotSupported($mediaId, 'php'));

        $this->mediaRepository->create(
            [
                [
                    'id' => $mediaId,
                ],
            ],
            $context
        );

        try {
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                'test-file',
                $mediaId,
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }
    }

    public function testWhitelistEvent(): void
    {
        $eventDidRun = false;
        $listenerClosure = static function () use (&$eventDidRun): void {
            $eventDidRun = true;
        };

        EventHookDispatcher::fromContainer(static::getContainer())->on(MediaFileExtensionWhitelistEvent::class, $listenerClosure);

        $tempFile = tempnam(sys_get_temp_dir(), '');
        static::assertIsString($tempFile);
        copy(self::TEST_IMAGE, $tempFile);

        $fileSize = filesize($tempFile);
        static::assertIsInt($fileSize);
        $mediaFile = new MediaFile($tempFile, 'image/png', 'png', $fileSize);

        $mediaId = Uuid::randomHex();

        $context = Context::createDefaultContext();

        $this->mediaRepository->create(
            [
                [
                    'id' => $mediaId,
                ],
            ],
            $context
        );

        try {
            $this->fileSaver->persistFileToMedia(
                $mediaFile,
                'test-file',
                $mediaId,
                $context
            );
        } finally {
            if (\is_file($tempFile)) {
                unlink($tempFile);
            }
        }

        static::assertTrue($eventDidRun, 'The media_whitelist.before_filter event did not run');
    }
}
