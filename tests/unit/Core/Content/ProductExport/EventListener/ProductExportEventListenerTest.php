<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\EventListener;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\EventListener\ProductExportEventListener;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportEventListener::class)]
class ProductExportEventListenerTest extends TestCase
{
    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('editedExportProvider')]
    public function testAfterWriteResetsFlagsAndKeepsTheFileOnlyWhileTheSchedulerFeedUrlStaysTheSame(bool $generateByCronjob, int $interval, string $operation, array $payload, bool $deletesFile): void
    {
        $id = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $entity = new ProductExportEntity();
        $entity->setId($id);
        $entity->setUniqueIdentifier($id);
        $entity->setFileName('UnitTest.csv');
        $entity->setGenerateByCronjob($generateByCronjob);
        $entity->setInterval($interval);

        $productExportRepository = $this->createMock(EntityRepository::class);
        $productExportRepository
            ->expects($this->once())
            ->method('update')
            ->with(static::callback(static function (array $payload) use ($id): bool {
                $first = $payload[0] ?? [];

                return ($first['id'] ?? null) === $id
                    && \array_key_exists('generatedAt', $first)
                    && $first['generatedAt'] === null
                    && \array_key_exists('nextGenerationAt', $first)
                    && $first['nextGenerationAt'] === null
                    && \array_key_exists('isRunning', $first)
                    && $first['isRunning'] === false;
            }), $context);

        $productExportRepository
            ->method('search')
            ->willReturn(new EntitySearchResult(
                'product_export',
                1,
                new ProductExportCollection([$entity]),
                null,
                new Criteria([$id]),
                $context
            ));

        $fileHandler = $this->createMock(ProductExportFileHandlerInterface::class);
        $fileHandler
            ->expects($deletesFile ? $this->once() : $this->never())
            ->method('getFilePath')
            ->with(static::isInstanceOf(ProductExportEntity::class))
            ->willReturn('/export/UnitTest.csv');

        $fs = $this->createMock(FilesystemOperator::class);
        $fs->expects($deletesFile ? $this->once() : $this->never())->method('fileExists')->with('/export/UnitTest.csv')->willReturn(true);
        $fs->expects($deletesFile ? $this->once() : $this->never())->method('delete')->with('/export/UnitTest.csv');

        $listener = new ProductExportEventListener($productExportRepository, $fileHandler, $fs);

        $writeResult = new EntityWriteResult(['id' => $id], $payload, 'product_export', $operation);
        $event = new EntityWrittenEvent('product_export', [$writeResult], $context);

        $listener->afterWrite($event);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('skipPayloadProvider')]
    public function testAfterWriteSkipsWhenPayloadContainsManagedFields(array $payload): void
    {
        $context = Context::createDefaultContext();

        $productExportRepository = $this->createMock(EntityRepository::class);
        $productExportRepository->expects($this->never())->method('update');
        $productExportRepository->expects($this->never())->method('search');

        $fileHandler = $this->createMock(ProductExportFileHandlerInterface::class);
        $fileHandler->expects($this->never())->method('getFilePath');

        $fs = $this->createMock(FilesystemOperator::class);
        $fs->expects($this->never())->method('fileExists');
        $fs->expects($this->never())->method('delete');

        $listener = new ProductExportEventListener($productExportRepository, $fileHandler, $fs);

        $writeResult = new EntityWriteResult(['id' => Uuid::randomHex()], $payload, 'product_export', EntityWriteResult::OPERATION_UPDATE);
        $event = new EntityWrittenEvent('product_export', [$writeResult], $context);

        $listener->afterWrite($event);
    }

    public function testAfterWriteStopsWhenTheExportNoLongerExists(): void
    {
        $id = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $productExportRepository = $this->createMock(EntityRepository::class);
        $productExportRepository->expects($this->once())->method('update');
        $productExportRepository
            ->method('search')
            ->willReturn(new EntitySearchResult(
                'product_export',
                0,
                new ProductExportCollection(),
                null,
                new Criteria([$id]),
                $context
            ));

        $fileHandler = $this->createMock(ProductExportFileHandlerInterface::class);
        $fileHandler->expects($this->never())->method('getFilePath');

        $fs = $this->createMock(FilesystemOperator::class);
        $fs->expects($this->never())->method('fileExists');

        $listener = new ProductExportEventListener($productExportRepository, $fileHandler, $fs);

        $writeResult = new EntityWriteResult(['id' => $id], ['interval' => 300], 'product_export', EntityWriteResult::OPERATION_UPDATE);
        $listener->afterWrite(new EntityWrittenEvent('product_export', [$writeResult], $context));
    }

    public function testSubscribesToTheProductExportWrittenEvent(): void
    {
        static::assertSame(['product_export.written' => 'afterWrite'], ProductExportEventListener::getSubscribedEvents());
    }

    public static function editedExportProvider(): \Generator
    {
        $update = EntityWriteResult::OPERATION_UPDATE;

        yield 'edited export without scheduler' => [false, 300, $update, ['interval' => 300], true];
        yield 'edited scheduler export with the interval Live' => [true, 0, $update, ['interval' => 0], true];
        yield 'edited scheduler export' => [true, 300, $update, ['interval' => 300], false];
        yield 'renamed scheduler export' => [true, 300, $update, ['fileName' => 'UnitTest.csv'], true];
        yield 'scheduler export with a new access key' => [true, 300, $update, ['accessKey' => 'new-access-key'], true];
        yield 'new scheduler export' => [true, 300, EntityWriteResult::OPERATION_INSERT, ['fileName' => 'UnitTest.csv', 'interval' => 300], true];
    }

    public static function skipPayloadProvider(): \Generator
    {
        yield 'explicit generatedAt update' => [[
            'generatedAt' => new \DateTime(),
        ]];

        yield 'explicit nextGenerationAt update' => [[
            'nextGenerationAt' => new \DateTime(),
        ]];

        yield 'explicit isRunning update' => [[
            'isRunning' => true,
        ]];
    }
}
