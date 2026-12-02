<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\AiOrigin;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\AiOrigin\AiOriginDetector;
use Shopware\Core\Content\Media\AiOrigin\ExifReader;
use Shopware\Core\Content\Media\AiOrigin\Format\JpegReader;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOriginIndexer;
use Shopware\Core\Content\Media\AiOrigin\Processor\XmpDigitalSourceTypeProcessor;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IterableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Tests\Unit\Core\Content\Media\AiOrigin\_fixtures\ProvenanceImageBuilder as Image;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MediaAiOriginIndexer::class)]
class MediaAiOriginIndexerTest extends TestCase
{
    public function testIteratesAllMediaOnTheMessageQueue(): void
    {
        $iterator = static::createStub(IterableQuery::class);
        $iterator->method('fetch')->willReturn([1 => 'media-1', 2 => 'media-2']);
        $iterator->method('getOffset')->willReturn(['offset' => 2]);

        $message = $this->indexer(iterator: $iterator)->iterate(null);

        static::assertInstanceOf(EntityIndexingMessage::class, $message);
        static::assertSame(['media-1', 'media-2'], $message->getData());
        static::assertSame(['offset' => 2], $message->getOffset());
        static::assertTrue($message->forceQueue());
    }

    public function testIterationEndsWithTheLastMedia(): void
    {
        $iterator = static::createStub(IterableQuery::class);
        $iterator->method('fetch')->willReturn([]);

        static::assertNull($this->indexer(iterator: $iterator)->iterate(['offset' => 2]));
    }

    public function testSavesTheDetectedOriginsOfABatchInOneUpdate(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('media/generated.jpg', Image::jpeg(xmpPackets: [Image::xmp(Image::TRAINED)]));
        $filesystem->write('media/modified.jpg', Image::jpeg(xmpPackets: [Image::xmp(Image::COMPOSITE)]));
        $filesystem->write('media/photo.jpg', Image::jpeg(comment: 'a photo'));

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => 'id-generated', 'path' => 'media/generated.jpg', 'file_extension' => 'jpg', 'private' => '0'],
            ['id' => 'id-modified', 'path' => 'media/modified.jpg', 'file_extension' => 'jpg', 'private' => '0'],
            ['id' => 'id-photo', 'path' => 'media/photo.jpg', 'file_extension' => 'jpg', 'private' => '0'],
            ['id' => 'id-missing', 'path' => 'media/missing.jpg', 'file_extension' => 'jpg', 'private' => '0'],
        ]);
        $repository = self::mediaRepository();

        $this->indexer($connection, $filesystem, repository: $repository)->handle(new EntityIndexingMessage(['0190c4b3a2f57d1e8b6c9d0e1f2a3b4c']));

        static::assertSame([[
            ['id' => 'id-generated', 'aiOrigin' => 'ai_generated'],
            ['id' => 'id-modified', 'aiOrigin' => 'ai_modified'],
        ]], $repository->updates);
    }

    public function testBatchWithoutDetectedOriginsWritesNothing(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('media/photo.jpg', Image::jpeg(comment: 'a photo'));

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => 'id-photo', 'path' => 'media/photo.jpg', 'file_extension' => 'jpg', 'private' => '0'],
        ]);
        $repository = self::mediaRepository();

        $this->indexer($connection, $filesystem, repository: $repository)->handle(new EntityIndexingMessage(['0190c4b3a2f57d1e8b6c9d0e1f2a3b4c']));

        static::assertSame([], $repository->updates);
    }

    public function testMessageWithoutIdsReadsNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllAssociative');

        $this->indexer($connection)->handle(new EntityIndexingMessage([]));
    }

    /**
     * @return StaticEntityRepository<MediaCollection>
     */
    private static function mediaRepository(): StaticEntityRepository
    {
        return new StaticEntityRepository([], new MediaDefinition());
    }

    /**
     * @param StaticEntityRepository<MediaCollection>|null $repository
     */
    private function indexer(
        ?Connection $connection = null,
        ?Filesystem $filesystem = null,
        ?IterableQuery $iterator = null,
        ?StaticEntityRepository $repository = null,
    ): MediaAiOriginIndexer {
        $iteratorFactory = static::createStub(IteratorFactory::class);
        $iteratorFactory->method('createIterator')->willReturn($iterator ?? static::createStub(IterableQuery::class));

        $filesystem ??= new Filesystem(new InMemoryFilesystemAdapter());
        $exifReader = new ExifReader();
        $detector = new AiOriginDetector(
            [new JpegReader($exifReader)],
            [new XmpDigitalSourceTypeProcessor()],
            $filesystem,
            new Filesystem(new InMemoryFilesystemAdapter()),
            new MockHttpClient(),
        );

        return new MediaAiOriginIndexer(
            $iteratorFactory,
            new MediaDefinition(),
            $connection ?? static::createStub(Connection::class),
            $repository ?? self::mediaRepository(),
            $detector,
        );
    }
}
