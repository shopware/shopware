<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Product;

use OpenSearch\Client;
use OpenSearch\Exception\BadRequestHttpException;
use OpenSearch\Namespaces\IndicesNamespace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\ElasticsearchRegistry;
use Shopware\Elasticsearch\Framework\SystemUpdateListener;
use Shopware\Elasticsearch\Product\ElasticsearchProductDefinition;
use Shopware\Elasticsearch\Product\ElasticsearchProductException;
use Shopware\Elasticsearch\Product\LanguageSubscriber;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LanguageSubscriber::class)]
class LanguageSubscriberTest extends TestCase
{
    public function testSubscribedEvents(): void
    {
        static::assertSame([
            'language.written' => 'onLanguageWritten',
        ], LanguageSubscriber::getSubscribedEvents());
    }

    public function testOnLanguageWrittenWithoutEsEnabled(): void
    {
        $esHelper = $this->createMock(ElasticsearchHelper::class);
        $esHelper->expects($this->once())->method('allowIndexing')->willReturn(false);

        $subscriber = new LanguageSubscriber(
            $esHelper,
            static::createStub(ElasticsearchRegistry::class),
            static::createStub(Client::class),
            static::createStub(AbstractKeyValueStorage::class),
        );

        $event = $this->createMock(EntityWrittenEvent::class);
        $event
            ->expects($this->never())
            ->method('getResults');

        $subscriber->onLanguageWritten($event);
    }

    public function testOnLanguageWrittenWithoutEsDefinition(): void
    {
        $esHelper = $this->createMock(ElasticsearchHelper::class);
        $esHelper->expects($this->once())->method('allowIndexing')->willReturn(true);

        $writeResult = new EntityWriteResult(Uuid::randomHex(), [], OrderDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE);

        $subscriber = new LanguageSubscriber(
            $esHelper,
            static::createStub(ElasticsearchRegistry::class),
            static::createStub(Client::class),
            static::createStub(AbstractKeyValueStorage::class),
        );

        $event = $this->createMock(EntityWrittenEvent::class);
        $event
            ->expects($this->once())
            ->method('getResults')->willReturn(new EntityWriteResultCollection([$writeResult]));

        $subscriber->onLanguageWritten($event);
    }

    public function testOnLanguageWrittenWithoutInsertOperation(): void
    {
        $esHelper = $this->createMock(ElasticsearchHelper::class);
        $esHelper->expects($this->once())->method('allowIndexing')->willReturn(true);

        $writeResult = new EntityWriteResult(Uuid::randomHex(), [], ProductDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE);
        $registry = $this->createMock(ElasticsearchRegistry::class);
        $registry->expects($this->never())->method('getDefinitions')->willReturn([new ProductDefinition()]);

        $subscriber = new LanguageSubscriber(
            $esHelper,
            $registry,
            static::createStub(Client::class),
            static::createStub(AbstractKeyValueStorage::class),
        );

        $event = $this->createMock(EntityWrittenEvent::class);
        $event
            ->expects($this->once())
            ->method('getResults')->willReturn(new EntityWriteResultCollection([$writeResult]));

        $subscriber->onLanguageWritten($event);
    }

    public function testOnLanguageWrittenWithoutExistingIndex(): void
    {
        $esHelper = $this->createMock(ElasticsearchHelper::class);
        $esHelper->expects($this->once())->method('allowIndexing')->willReturn(true);
        $esHelper->expects($this->once())->method('getIndexName')->willReturn('sw_product');

        $writeResult = new EntityWriteResult(Uuid::randomHex(), [], ProductDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT);
        $registry = $this->createMock(ElasticsearchRegistry::class);
        $esProductDefinition = $this->createMock(ElasticsearchProductDefinition::class);
        $esProductDefinition->expects($this->once())->method('getEntityDefinition')->willReturn(new ProductDefinition());
        $registry->expects($this->once())->method('getDefinitions')->willReturn([$esProductDefinition]);

        $client = static::createStub(Client::class);
        $namespace = $this->createMock(IndicesNamespace::class);
        $namespace->expects($this->once())->method('exists')->with(['index' => 'sw_product'])->willReturn(false);

        $client->method('indices')->willReturn($namespace);

        $subscriber = new LanguageSubscriber(
            $esHelper,
            $registry,
            $client,
            static::createStub(AbstractKeyValueStorage::class),
        );

        $event = $this->createMock(EntityWrittenEvent::class);
        $event
            ->expects($this->once())
            ->method('getResults')->willReturn(new EntityWriteResultCollection([$writeResult]));

        $subscriber->onLanguageWritten($event);
    }

    public function testOnLanguageWritten(): void
    {
        $esHelper = $this->createMock(ElasticsearchHelper::class);
        $esHelper->expects($this->once())->method('allowIndexing')->willReturn(true);
        $esHelper->expects($this->once())->method('getIndexName')->willReturn('sw_product');

        $writeResult = new EntityWriteResult(Uuid::randomHex(), [], LanguageDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT);
        $client = static::createStub(Client::class);
        $registry = $this->createMock(ElasticsearchRegistry::class);
        $esProductDefinition = $this->createMock(ElasticsearchProductDefinition::class);
        $esProductDefinition->expects($this->once())->method('getEntityDefinition')->willReturn(new ProductDefinition());
        $esProductDefinition->expects($this->once())->method('getMapping')->willReturn([
            'properties' => [
                'field1' => 'test1',
                'field2' => 'test2',
            ],
        ]);
        $registry->expects($this->once())->method('getDefinitions')->willReturn([$esProductDefinition]);

        $namespace = $this->createMock(IndicesNamespace::class);
        $namespace->expects($this->once())->method('putMapping')->with([
            'index' => 'sw_product',
            'body' => [
                'properties' => [
                    'field1' => 'test1',
                    'field2' => 'test2',
                ],
            ],
        ]);

        $namespace->expects($this->once())->method('exists')->with(['index' => 'sw_product'])->willReturn(true);

        $client->method('indices')->willReturn($namespace);

        $subscriber = new LanguageSubscriber(
            $esHelper,
            $registry,
            $client,
            static::createStub(AbstractKeyValueStorage::class),
        );

        $event = $this->createMock(EntityWrittenEvent::class);
        $event
            ->expects($this->once())
            ->method('getResults')->willReturn(new EntityWriteResultCollection([$writeResult]));

        $subscriber->onLanguageWritten($event);
    }

    public function testOnLanguageWrittenSchedulesReindexForReindexableMappingError(): void
    {
        $esHelper = $this->createMock(ElasticsearchHelper::class);
        $esHelper->expects($this->once())->method('allowIndexing')->willReturn(true);
        $esHelper->expects($this->once())->method('getIndexName')->willReturn('sw_product');
        $esHelper->expects($this->once())->method('logAndThrowException')->with(
            static::callback(static function (ElasticsearchProductException $exception): bool {
                return $exception->getMessage() === 'One or more fields already exist in the index with different types. Please reset the index and rebuild it.';
            }),
        )->willReturn(false);

        $writeResult = new EntityWriteResult(Uuid::randomHex(), [], LanguageDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT);
        $esProductDefinition = $this->createMock(ElasticsearchProductDefinition::class);
        $esProductDefinition->expects($this->exactly(2))->method('getEntityDefinition')->willReturn(new ProductDefinition());
        $esProductDefinition->expects($this->once())->method('getMapping')->willReturn(['properties' => []]);
        $registry = new ElasticsearchRegistry([$esProductDefinition]);

        $client = static::createStub(Client::class);
        $namespace = $this->createMock(IndicesNamespace::class);
        $namespace->expects($this->once())->method('exists')->with(['index' => 'sw_product'])->willReturn(true);
        $namespace->expects($this->once())->method('putMapping')->willThrowException(
            new BadRequestHttpException('mapper [field] cannot be changed from type [text] to [keyword]'),
        );
        $client->method('indices')->willReturn($namespace);

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->expects($this->once())->method('get')->with(SystemUpdateListener::CONFIG_KEY, [])->willReturn([]);
        $storage->expects($this->once())->method('set')->with(SystemUpdateListener::CONFIG_KEY, [ProductDefinition::ENTITY_NAME]);

        $subscriber = new LanguageSubscriber($esHelper, $registry, $client, $storage);

        $event = $this->createMock(EntityWrittenEvent::class);
        $event->expects($this->once())->method('getResults')->willReturn(new EntityWriteResultCollection([$writeResult]));

        $subscriber->onLanguageWritten($event);
    }

    public function testOnLanguageWrittenSchedulesReindexBeforeRethrowing(): void
    {
        $esHelper = static::createStub(ElasticsearchHelper::class);
        $esHelper->method('allowIndexing')->willReturn(true);
        $esHelper->method('getIndexName')->willReturn('sw_product');
        $esHelper->method('logAndThrowException')->willReturnCallback(static fn (\Throwable $exception): never => throw $exception);

        $esProductDefinition = static::createStub(ElasticsearchProductDefinition::class);
        $esProductDefinition->method('getEntityDefinition')->willReturn(new ProductDefinition());
        $esProductDefinition->method('getMapping')->willReturn(['properties' => []]);

        $namespace = static::createStub(IndicesNamespace::class);
        $namespace->method('exists')->willReturn(true);
        $namespace->method('putMapping')->willThrowException(
            new BadRequestHttpException('mapper [field] cannot be changed from type [text] to [keyword]'),
        );

        $client = static::createStub(Client::class);
        $client->method('indices')->willReturn($namespace);

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->method('get')->willReturn([]);
        $storage->expects($this->once())->method('set')->with(SystemUpdateListener::CONFIG_KEY, [ProductDefinition::ENTITY_NAME]);

        $subscriber = new LanguageSubscriber($esHelper, new ElasticsearchRegistry([$esProductDefinition]), $client, $storage);

        $writeResult = new EntityWriteResult(Uuid::randomHex(), [], LanguageDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT);
        $event = static::createStub(EntityWrittenEvent::class);
        $event->method('getResults')->willReturn(new EntityWriteResultCollection([$writeResult]));

        $this->expectException(ElasticsearchProductException::class);

        $subscriber->onLanguageWritten($event);
    }

    public function testOnLanguageWrittenDoesNotScheduleReindexForNonReindexableMappingError(): void
    {
        $exception = new BadRequestHttpException('unrelated mapping error');
        $esHelper = $this->createMock(ElasticsearchHelper::class);
        $esHelper->expects($this->once())->method('allowIndexing')->willReturn(true);
        $esHelper->expects($this->once())->method('getIndexName')->willReturn('sw_product');
        $esHelper->expects($this->once())->method('logAndThrowException')->with($exception)->willReturn(false);

        $writeResult = new EntityWriteResult(Uuid::randomHex(), [], LanguageDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT);
        $esProductDefinition = $this->createMock(ElasticsearchProductDefinition::class);
        $esProductDefinition->expects($this->once())->method('getEntityDefinition')->willReturn(new ProductDefinition());
        $esProductDefinition->expects($this->once())->method('getMapping')->willReturn(['properties' => []]);
        $registry = new ElasticsearchRegistry([$esProductDefinition]);

        $client = static::createStub(Client::class);
        $namespace = $this->createMock(IndicesNamespace::class);
        $namespace->expects($this->once())->method('exists')->with(['index' => 'sw_product'])->willReturn(true);
        $namespace->expects($this->once())->method('putMapping')->willThrowException($exception);
        $client->method('indices')->willReturn($namespace);

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->expects($this->once())->method('get')->with(SystemUpdateListener::CONFIG_KEY, [])->willReturn([]);
        $storage->expects($this->never())->method('set');

        $subscriber = new LanguageSubscriber($esHelper, $registry, $client, $storage);

        $event = $this->createMock(EntityWrittenEvent::class);
        $event->expects($this->once())->method('getResults')->willReturn(new EntityWriteResultCollection([$writeResult]));

        $subscriber->onLanguageWritten($event);
    }
}
