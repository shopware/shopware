<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\EventListener;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\EventListener\ProductExportEventListener;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportDefinition;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Content\ProductStream\ProductStreamDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\ChangeSet;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportEventListener::class)]
class ProductExportEventListenerTest extends TestCase
{
    #[DataProvider('editedExportProvider')]
    public function testAfterWriteResetsFlagsAndKeepsTheFileOnlyWhileTheSchedulerFeedUrlAndFormatStayTheSame(bool $generateByCronjob, int $interval, string $operation, ?ChangeSet $changeSet, bool $deletesFile, bool $endsRun = true): void
    {
        $id = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $entity = new ProductExportEntity();
        $entity->setId($id);
        $entity->setUniqueIdentifier($id);
        $entity->setFileName('UnitTest.csv');
        $entity->setAccessKey('access-key');
        $entity->setEncoding(ProductExportEntity::ENCODING_UTF8);
        $entity->setFileFormat(ProductExportEntity::FILE_FORMAT_CSV);
        $entity->setGenerateByCronjob($generateByCronjob);
        $entity->setInterval($interval);

        $productExportRepository = $this->createMock(EntityRepository::class);
        $productExportRepository
            ->expects($this->once())
            ->method('update')
            ->with(static::callback(static function (array $payload) use ($id, $endsRun): bool {
                $first = $payload[0] ?? [];

                return ($first['id'] ?? null) === $id
                    && \array_key_exists('generatedAt', $first)
                    && $first['generatedAt'] === null
                    && \array_key_exists('nextGenerationAt', $first)
                    && $first['nextGenerationAt'] === null
                    && ($endsRun ? ($first['isRunning'] ?? null) === false : !\array_key_exists('isRunning', $first));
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

        $writeResult = new EntityWriteResult(['id' => $id], [], 'product_export', $operation, changeSet: $changeSet);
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

    /**
     * @param array<string, mixed> $secondPayload
     */
    #[DataProvider('repeatedUpdateProvider')]
    public function testAfterWriteEndsTheRunWhenAnyUpdateOfTheWriteChangesTheExport(array $secondPayload, bool $endsRun): void
    {
        $exportDefinition = new ProductExportDefinition();
        new StaticDefinitionInstanceRegistry(
            [$exportDefinition],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $id = Uuid::randomHex();
        $productExportRepository = new StaticEntityRepository([new ProductExportCollection()]);

        $state = ['id' => Uuid::fromHexToBytes($id), 'interval' => '300', 'header_template' => 'header', 'updated_at' => '2026-12-24 00:00:00.000'];
        $payloads = [$secondPayload, ['interval' => 300, 'updated_at' => '2026-12-25 00:00:00.000']];
        $commands = array_map(static fn (array $payload): UpdateCommand => new UpdateCommand(
            $exportDefinition,
            $payload,
            ['id' => Uuid::fromHexToBytes($id)],
            static::createStub(EntityExistence::class),
            '/0'
        ), $payloads);

        $listener = new ProductExportEventListener(
            $productExportRepository,
            static::createStub(ProductExportFileHandlerInterface::class),
            static::createStub(FilesystemOperator::class)
        );
        $writeEvent = EntityWriteEvent::create(WriteContext::createFromContext(Context::createDefaultContext()), $commands);
        $listener->requestChangeSet($writeEvent);
        foreach ($commands as $command) {
            $command->setChangeSet(new ChangeSet($state, $command->getPayload(), false));
        }
        $writeEvent->success();

        $writeResult = new EntityWriteResult($id, [], 'product_export', EntityWriteResult::OPERATION_UPDATE, changeSet: $commands[1]->getChangeSet());
        $listener->afterWrite(new EntityWrittenEvent('product_export', [$writeResult], Context::createDefaultContext()));

        $update = $productExportRepository->updates[0][0];
        static::assertNull($update['generatedAt']);
        static::assertNull($update['nextGenerationAt']);
        static::assertSame($endsRun, \array_key_exists('isRunning', $update));
    }

    public static function repeatedUpdateProvider(): \Generator
    {
        yield 'unchanged values only' => [['header_template' => 'header'], false];
        yield 'changed value in an earlier update' => [['header_template' => 'edited'], true];
    }

    public function testRequestsAChangeSetForUpdatedExportsOnly(): void
    {
        $exportDefinition = new ProductExportDefinition();
        $streamDefinition = new ProductStreamDefinition();
        new StaticDefinitionInstanceRegistry(
            [$exportDefinition, $streamDefinition],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $primaryKey = ['id' => Uuid::randomBytes()];
        $existence = static::createStub(EntityExistence::class);
        $exportUpdate = new UpdateCommand($exportDefinition, ['interval' => 300], $primaryKey, $existence, '/0');
        $exportInsert = new InsertCommand($exportDefinition, ['interval' => 300], $primaryKey, $existence, '/1');
        $streamUpdate = new UpdateCommand($streamDefinition, ['invalid' => 0], $primaryKey, $existence, '/2');

        $listener = new ProductExportEventListener(
            static::createStub(EntityRepository::class),
            static::createStub(ProductExportFileHandlerInterface::class),
            static::createStub(FilesystemOperator::class)
        );
        $listener->requestChangeSet(EntityWriteEvent::create(
            WriteContext::createFromContext(Context::createDefaultContext()),
            [$exportUpdate, $exportInsert, $streamUpdate]
        ));

        static::assertTrue($exportUpdate->requiresChangeSet());
        static::assertFalse($streamUpdate->requiresChangeSet());
    }

    public function testSubscribesToTheProductExportWriteEvents(): void
    {
        static::assertSame([
            EntityWriteEvent::class => 'requestChangeSet',
            'product_export.written' => 'afterWrite',
        ], ProductExportEventListener::getSubscribedEvents());
    }

    public static function editedExportProvider(): \Generator
    {
        $update = EntityWriteResult::OPERATION_UPDATE;
        $current = [
            'file_name' => 'UnitTest.csv',
            'access_key' => 'access-key',
            'encoding' => ProductExportEntity::ENCODING_UTF8,
            'file_format' => ProductExportEntity::FILE_FORMAT_CSV,
        ];

        yield 'edited export without scheduler' => [false, 300, $update, new ChangeSet($current + ['interval' => '600'], ['interval' => 300], false), true];
        yield 'edited scheduler export with the interval Live' => [true, 0, $update, new ChangeSet($current + ['interval' => '600'], ['interval' => 300], false), true];
        yield 'edited scheduler export' => [true, 300, $update, new ChangeSet($current + ['interval' => '600'], ['interval' => 300], false), false];
        yield 'scheduler export saved with unchanged values' => [true, 300, $update, new ChangeSet($current, $current, false), false, false];
        yield 'renamed scheduler export' => [true, 300, $update, new ChangeSet(['file_name' => 'Previous.csv'] + $current, $current, false), true];
        yield 'scheduler export with a new access key' => [true, 300, $update, new ChangeSet(['access_key' => 'previous-access-key'] + $current, $current, false), true];
        yield 'scheduler export with a new encoding' => [true, 300, $update, new ChangeSet(['encoding' => ProductExportEntity::ENCODING_ISO88591] + $current, $current, false), true];
        yield 'scheduler export with a new file format' => [true, 300, $update, new ChangeSet(['file_format' => ProductExportEntity::FILE_FORMAT_XML] + $current, $current, false), true];
        yield 'scheduler export with a new access key from another update in the same write' => [true, 300, $update, new ChangeSet(['access_key' => 'previous-access-key'] + $current, [], false), true, false];
        yield 'scheduler export updated without a change set' => [true, 300, $update, null, true];
        yield 'new scheduler export' => [true, 300, EntityWriteResult::OPERATION_INSERT, null, true];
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
