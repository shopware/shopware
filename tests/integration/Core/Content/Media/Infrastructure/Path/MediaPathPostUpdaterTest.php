<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media\Infrastructure\Path;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Core\Application\MediaLocationBuilder;
use Shopware\Core\Content\Media\Core\Application\MediaPathStorage;
use Shopware\Core\Content\Media\Core\Application\MediaPathUpdater;
use Shopware\Core\Content\Media\Core\Strategy\PlainPathStrategy;
use Shopware\Core\Content\Media\Infrastructure\Path\MediaPathPostUpdater;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidationSubscriber;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('discovery')]
class MediaPathPostUpdaterTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testIterate(): void
    {
        $updater = new MediaPathPostUpdater(
            static::getContainer()->get(IteratorFactory::class),
            static::getContainer()->get(MediaPathUpdater::class),
            static::getContainer()->get(Connection::class),
            static::getContainer()->get(CacheInvalidationSubscriber::class),
        );

        $ids = new IdsCollection();

        $queue = new MultiInsertQueryQueue(static::getContainer()->get(Connection::class), 250);
        $queue->addInsert('media', ['id' => $ids->getBytes('media-1'), 'file_name' => 'test', 'file_extension' => 'png', 'created_at' => '2021-01-01 00:00:00']);
        $queue->addInsert('media', ['id' => $ids->getBytes('media-2'), 'file_name' => 'test', 'file_extension' => 'png', 'created_at' => '2021-01-01 00:00:00']);
        $queue->addInsert('media', ['id' => $ids->getBytes('media-3'), 'file_name' => 'test', 'path' => 'foo', 'file_extension' => 'png', 'created_at' => '2021-01-01 00:00:00']);

        $queue->execute();

        $message = $updater->iterate(null);

        static::assertNotNull($message);
        // There are some medias, like dummy theme images etc. that are created by the system and can not be cleaned up because of FKs
        $data = $message->getData();
        static::assertIsArray($data);
        static::assertNotCount(0, $data);
        static::assertContains($ids->get('media-1'), $data);
        static::assertContains($ids->get('media-2'), $data);
        static::assertContains($ids->get('media-3'), $data);
        static::assertGreaterThanOrEqual(3, $message->getOffset());
    }

    public function testHandle(): void
    {
        $internal = new MediaPathUpdater(
            new PlainPathStrategy(),
            static::getContainer()->get(MediaLocationBuilder::class),
            static::getContainer()->get(MediaPathStorage::class)
        );

        $ids = new IdsCollection();
        $message = new EntityIndexingMessage([$ids->get('media-1'), $ids->get('media-2'), $ids->get('media-3')]);

        $cacheInvalidationSubscriber = $this->createMock(CacheInvalidationSubscriber::class);
        $cacheInvalidationSubscriber->expects($this->once())->method('invalidateMediaIds')->with($message->getData());

        $updater = new MediaPathPostUpdater(
            static::getContainer()->get(IteratorFactory::class),
            $internal,
            static::getContainer()->get(Connection::class),
            $cacheInvalidationSubscriber,
        );

        $queue = new MultiInsertQueryQueue(static::getContainer()->get(Connection::class), 250);
        $queue->addInsert('media', ['id' => $ids->getBytes('media-1'), 'file_name' => 'media-1', 'file_extension' => 'png', 'created_at' => '2021-01-01 00:00:00']);
        $queue->addInsert('media', ['id' => $ids->getBytes('media-2'), 'file_name' => 'media-2', 'file_extension' => 'png', 'created_at' => '2021-01-01 00:00:00']);
        $queue->addInsert('media', ['id' => $ids->getBytes('media-3'), 'file_name' => 'media-3', 'path' => 'already/generated.png', 'file_extension' => 'png', 'created_at' => '2021-01-01 00:00:00']);
        $queue->execute();

        $updater->handle($message);

        $paths = static::getContainer()
            ->get(Connection::class)
            ->fetchFirstColumn(
                'SELECT path FROM media WHERE id IN (:ids)',
                ['ids' => $ids->getByteList(['media-1', 'media-2'])],
                ['ids' => ArrayParameterType::BINARY]
            );

        static::assertCount(2, $paths);
        static::assertContains('media/media-1.png', $paths);
        static::assertContains('media/media-2.png', $paths);
    }
}
