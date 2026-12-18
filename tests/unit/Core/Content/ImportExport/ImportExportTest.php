<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ImportExport;

use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\ImportExport\Aggregate\ImportExportFile\ImportExportFileEntity;
use Shopware\Core\Content\ImportExport\Aggregate\ImportExportLog\ImportExportLogEntity;
use Shopware\Core\Content\ImportExport\Event\EnrichExportCriteriaEvent;
use Shopware\Core\Content\ImportExport\Event\ImportExportBeforeExportRecordEvent;
use Shopware\Core\Content\ImportExport\Event\ImportExportBeforeImportRecordEvent;
use Shopware\Core\Content\ImportExport\Event\ImportExportBeforeImportRowEvent;
use Shopware\Core\Content\ImportExport\Event\ImportExportExceptionExportRecordEvent;
use Shopware\Core\Content\ImportExport\ImportExport;
use Shopware\Core\Content\ImportExport\Processing\Pipe\AbstractPipe;
use Shopware\Core\Content\ImportExport\Processing\Reader\AbstractReader;
use Shopware\Core\Content\ImportExport\Processing\Writer\AbstractWriter;
use Shopware\Core\Content\ImportExport\Service\FileService;
use Shopware\Core\Content\ImportExport\Service\ImportExportService;
use Shopware\Core\Content\ImportExport\Strategy\Import\ImportStrategyService;
use Shopware\Core\Content\ImportExport\Struct\Config;
use Shopware\Core\Content\ImportExport\Struct\ImportResult;
use Shopware\Core\Content\ImportExport\Struct\Progress;
use Shopware\Core\Content\Product\Aggregate\ProductKeywordDictionary\ProductKeywordDictionaryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductKeywordDictionary\ProductKeywordDictionaryEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteCommandExceptionEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(ImportExport::class)]
class ImportExportTest extends TestCase
{
    public function testImportWithFinishedProgress(): void
    {
        $reader = $this->createMock(AbstractReader::class);
        $reader->expects($this->never())->method('read');

        $writer = $this->createMock(AbstractWriter::class);
        $writer->expects($this->never())->method('append');

        $pipe = $this->createMock(AbstractPipe::class);
        $pipe->expects($this->never())->method('in');
        $pipe->expects($this->never())->method('out');

        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
            'file' => (new ImportExportFileEntity())->assign([
                'path' => 'foobar', 'size' => 1337,
            ]),
            'records' => 5,
        ]);

        $importExportService = static::createStub(ImportExportService::class);
        $importExportService->method('findLog')->willReturn($logEntity);

        $repository = StaticEntityRepository::of(OrderCollection::class, [], new OrderDefinition());

        $importExport = new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            new EventDispatcher(),
            static::createStub(Connection::class),
            $repository,
            $pipe,
            $reader,
            $writer,
            static::createStub(FileService::class),
            static::createStub(ImportStrategyService::class)
        );

        $importExportService->method('getProgress')
            ->willReturnCallback(
                static fn (): Progress => new Progress($logEntity->getId(), $logEntity->getState())
            );

        $logEntity->setState(Progress::STATE_SUCCEEDED);
        $importExport->import(Context::createDefaultContext());

        $logEntity->setState(Progress::STATE_ABORTED);
        $importExport->import(Context::createDefaultContext());

        $logEntity->setState(Progress::STATE_FAILED);
        $importExport->import(Context::createDefaultContext());
    }

    public function testImport(): void
    {
        $reader = $this->createMock(AbstractReader::class);
        $reader->expects($this->once())->method('read')->willReturn([
            ['id' => 'id1', 'name' => 'foo'],
            ['id' => 'id2', 'name' => 'baz'],
            ['id' => 'id3', 'name' => 'bar'],
        ]);

        $writer = $this->createMock(AbstractWriter::class);
        $writer->expects($this->never())->method('append');

        $pipe = $this->createMock(AbstractPipe::class);
        $pipe->expects($this->never())->method('in');
        $pipe->expects($this->exactly(3))->method('out')->willReturnOnConsecutiveCalls([
            'id1' => ['id' => 'id1', 'name' => 'foo'],
        ], [
            'id2' => ['id' => 'id2', 'name' => 'baz'],
        ], [
            'id3' => ['id' => 'id3', 'name' => 'bar'],
        ]);

        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
            'activity' => ImportExportLogEntity::ACTIVITY_IMPORT,
            'file' => (new ImportExportFileEntity())->assign([
                'originalName' => 'customer.csv',
                'expireDate' => new \DateTimeImmutable(),
                'path' => 'foobar',
                'size' => 1337,
            ]),
            'records' => 5,
        ]);

        $importExportBeforeImportRowEventCount = 0;
        $importExportBeforeImportRecordEventCount = 0;

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(
            ImportExportBeforeImportRowEvent::class,
            static function () use (&$importExportBeforeImportRowEventCount): void {
                ++$importExportBeforeImportRowEventCount;
            }
        );
        $eventDispatcher->addListener(
            ImportExportBeforeImportRecordEvent::class,
            static function () use (&$importExportBeforeImportRecordEventCount): void {
                ++$importExportBeforeImportRecordEventCount;
            }
        );

        $importExportService = static::createStub(ImportExportService::class);
        $importExportService->method('findLog')->willReturn($logEntity);

        $importStrategyService = static::createStub(ImportStrategyService::class);
        $importStrategyService->method('import')->willReturn(new ImportResult([], []));
        $importStrategyService->method('commit')->willReturn(new ImportResult([], []));

        $repository = StaticEntityRepository::of(CustomerCollection::class, [], new CustomerDefinition());

        $importExport = new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            $eventDispatcher,
            static::createStub(Connection::class),
            $repository,
            $pipe,
            $reader,
            $writer,
            static::createStub(FileService::class),
            $importStrategyService
        );

        $importExportService->method('getProgress')
            ->willReturnCallback(
                static fn (): Progress => new Progress($logEntity->getId(), $logEntity->getState())
            );

        $logEntity->setState(Progress::STATE_PROGRESS);
        $context = Context::createDefaultContext();

        static::assertFalse($context->hasState(Context::SKIP_TRIGGER_FLOW));
        $importExport->import($context);

        static::assertTrue($context->hasState(Context::SKIP_TRIGGER_FLOW));
        static::assertSame(3, $importExportBeforeImportRowEventCount);
        static::assertSame(3, $importExportBeforeImportRecordEventCount);
    }

    public function testDryRunImportRollsBackTransactionAndRemovesListenerOnException(): void
    {
        $reader = static::createStub(AbstractReader::class);
        $reader->method('read')->willReturn([['id' => 'id1']]);

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(
            ImportExportBeforeImportRowEvent::class,
            static function (): void {
                throw new \RuntimeException('row listener failed');
            }
        );

        $nestingLevel = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturnCallback(static function () use (&$nestingLevel): int {
            return $nestingLevel;
        });
        $connection->expects($this->once())->method('beginTransaction')->willReturnCallback(static function () use (&$nestingLevel): void {
            ++$nestingLevel;
        });
        $connection->expects($this->once())->method('rollBack')->willReturnCallback(static function () use (&$nestingLevel): void {
            --$nestingLevel;
        });

        $importExport = $this->createImportExportForCleanupTest(
            ImportExportLogEntity::ACTIVITY_DRYRUN,
            $eventDispatcher,
            $connection,
            $reader
        );

        try {
            $importExport->import(Context::createDefaultContext());
            static::fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $exception) {
            static::assertSame('row listener failed', $exception->getMessage());
        }

        static::assertSame(0, $nestingLevel);
        static::assertFalse($eventDispatcher->hasListeners(WriteCommandExceptionEvent::class));
    }

    public function testImportRemovesListenerWithoutRollingBackOuterTransactionOnException(): void
    {
        $reader = static::createStub(AbstractReader::class);
        $reader->method('read')->willReturn([['id' => 'id1']]);

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(
            ImportExportBeforeImportRowEvent::class,
            static function (): void {
                throw new \RuntimeException('row listener failed');
            }
        );

        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(1);
        $connection->expects($this->never())->method('beginTransaction');
        $connection->expects($this->never())->method('rollBack');

        $importExport = $this->createImportExportForCleanupTest(
            ImportExportLogEntity::ACTIVITY_IMPORT,
            $eventDispatcher,
            $connection,
            $reader
        );

        try {
            $importExport->import(Context::createDefaultContext());
            static::fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $exception) {
            static::assertSame('row listener failed', $exception->getMessage());
        }

        static::assertFalse($eventDispatcher->hasListeners(WriteCommandExceptionEvent::class));
    }

    public function testDryRunImportRollsBackOnceAndRemovesListenerOnSuccess(): void
    {
        $reader = static::createStub(AbstractReader::class);
        $reader->method('read')->willReturn([['id' => 'id1']]);

        $eventDispatcher = new EventDispatcher();

        $nestingLevel = 1;
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturnCallback(static function () use (&$nestingLevel): int {
            return $nestingLevel;
        });
        $connection->expects($this->once())->method('beginTransaction')->willReturnCallback(static function () use (&$nestingLevel): void {
            ++$nestingLevel;
        });
        $connection->expects($this->once())->method('rollBack')->willReturnCallback(static function () use (&$nestingLevel): void {
            --$nestingLevel;
        });

        $importExport = $this->createImportExportForCleanupTest(
            ImportExportLogEntity::ACTIVITY_DRYRUN,
            $eventDispatcher,
            $connection,
            $reader
        );

        $importExport->import(Context::createDefaultContext());

        static::assertSame(1, $nestingLevel);
        static::assertFalse($eventDispatcher->hasListeners(WriteCommandExceptionEvent::class));
    }

    public function testExportWithFinishedProgress(): void
    {
        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
        ]);

        $importExportService = static::createStub(ImportExportService::class);
        $importExportService->method('getProgress')
            ->willReturnCallback(
                static fn (): Progress => new Progress($logEntity->getId(), $logEntity->getState())
            );

        $eventDispatcher = new EventDispatcher();

        $pipe = $this->createMock(AbstractPipe::class);
        $pipe->expects($this->never())->method('in');
        $pipe->expects($this->never())->method('out');

        $reader = $this->createMock(AbstractReader::class);
        $reader->expects($this->never())->method('read');

        $writer = $this->createMock(AbstractWriter::class);
        $writer->expects($this->never())->method('append');

        $repository = StaticEntityRepository::of(CustomerCollection::class, [], new CustomerDefinition());

        $importExport = new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            $eventDispatcher,
            static::createStub(Connection::class),
            $repository,
            $pipe,
            $reader,
            $writer,
            static::createStub(FileService::class),
            static::createStub(ImportStrategyService::class)
        );

        $context = Context::createDefaultContext();

        $logEntity->setState(Progress::STATE_SUCCEEDED);
        static::assertEquals(new Progress($logEntity->getId(), $logEntity->getState()), $importExport->export($context, new Criteria(), 0));

        $logEntity->setState(Progress::STATE_FAILED);
        static::assertEquals(new Progress($logEntity->getId(), $logEntity->getState()), $importExport->export($context, new Criteria(), 0));

        $logEntity->setState(Progress::STATE_ABORTED);
        static::assertEquals(new Progress($logEntity->getId(), $logEntity->getState()), $importExport->export($context, new Criteria(), 0));
    }

    public function testSuccessfulExport(): void
    {
        $exportFileName = 'order_export.csv';

        $fileId = Uuid::randomHex();

        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
            'state' => Progress::STATE_PROGRESS,
            'fileId' => $fileId,
            'file' => (new ImportExportFileEntity())->assign([
                'id' => $fileId,
                'path' => 'tests/unit/Core/Content/ImportExport/fixtures/' . $exportFileName,
            ]),
        ]);

        $importExportService = static::createStub(ImportExportService::class);
        $importExportService->method('getProgress')
            ->willReturnCallback(
                static fn (): Progress => new Progress($logEntity->getId(), $logEntity->getState())
            );

        $enrichExportCriteriaEventCount = 0;
        $importExportBeforeExportRecordEventCount = 0;

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(
            EnrichExportCriteriaEvent::class,
            static function () use (&$enrichExportCriteriaEventCount): void {
                ++$enrichExportCriteriaEventCount;
            }
        );
        $eventDispatcher->addListener(
            ImportExportBeforeExportRecordEvent::class,
            static function () use (&$importExportBeforeExportRecordEventCount): void {
                ++$importExportBeforeExportRecordEventCount;
            }
        );

        $orderId = Uuid::randomHex();

        $repository = StaticEntityRepository::of(
            OrderCollection::class,
            [new EntitySearchResult(
                OrderDefinition::ENTITY_NAME,
                1,
                new EntityCollection([(new OrderEntity())->assign(['id' => $orderId])]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )],
            new OrderDefinition()
        );

        $pipe = $this->createMock(AbstractPipe::class);
        $pipe->expects($this->exactly(1))->method('in')->willReturnCallback(
            static function (Config $config, array $originalRecord): iterable {
                $serializedRecord = [];

                $serializedRecord['id'] = $originalRecord['id'];

                return $serializedRecord;
            }
        );
        $pipe->expects($this->never())->method('out');

        $reader = $this->createMock(AbstractReader::class);
        $reader->expects($this->never())->method('read');

        $writer = $this->createMock(AbstractWriter::class);
        $writer->expects($this->exactly(1))->method('append')->with(
            new Config([], [], []),
            [
                'id' => $orderId,
            ],
            0
        );
        $writer->expects($this->exactly(1))->method('flush');
        $writer->expects($this->exactly(1))->method('finish');

        $importExport = new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            $eventDispatcher,
            static::createStub(Connection::class),
            $repository,
            $pipe,
            $reader,
            $writer,
            static::createStub(FileService::class),
            static::createStub(ImportStrategyService::class)
        );

        $context = Context::createDefaultContext();
        $criteria = new Criteria();

        static::assertEquals(
            (new Progress($logEntity->getId(), Progress::STATE_SUCCEEDED))->assign([
                'offset' => 1,
                'total' => 1,
                'processedRecords' => 1,
            ]),
            $importExport->export($context, $criteria, 0)
        );

        static::assertSame(1, $enrichExportCriteriaEventCount);
        static::assertSame(1, $importExportBeforeExportRecordEventCount);
    }

    public function testSuccessfulExportOnEntitiesWithoutCreatedAt(): void
    {
        $exportFileName = 'product_keyword_dictionary.csv';

        $fileId = Uuid::randomHex();

        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
            'state' => Progress::STATE_PROGRESS,
            'fileId' => $fileId,
            'file' => (new ImportExportFileEntity())->assign([
                'id' => $fileId,
                'path' => 'tests/unit/Core/Content/ImportExport/fixtures/' . $exportFileName,
            ]),
        ]);

        $importExportService = static::createStub(ImportExportService::class);
        $importExportService->method('getProgress')
            ->willReturnCallback(
                static fn (): Progress => new Progress($logEntity->getId(), $logEntity->getState())
            );

        $enrichExportCriteriaEventCount = 0;
        $importExportBeforeExportRecordEventCount = 0;

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(
            EnrichExportCriteriaEvent::class,
            static function () use (&$enrichExportCriteriaEventCount): void {
                ++$enrichExportCriteriaEventCount;
            }
        );
        $eventDispatcher->addListener(
            ImportExportBeforeExportRecordEvent::class,
            static function () use (&$importExportBeforeExportRecordEventCount): void {
                ++$importExportBeforeExportRecordEventCount;
            }
        );

        $dictId = Uuid::randomHex();

        $repository = StaticEntityRepository::of(
            OrderCollection::class,
            [
                static function (Criteria $criteria, Context $ctx) use ($dictId): EntitySearchResult {
                    $sortings = $criteria->getSorting();

                    static::assertNotCount(0, $sortings, 'Expected export to add at least one sorting');
                    static::assertCount(
                        0,
                        \array_filter($sortings, static fn (FieldSorting $s): bool => $s->getField() === 'createdAt'),
                        'Export must not sort by createdAt for entities without that field'
                    );
                    static::assertCount(
                        1,
                        \array_filter($sortings, static fn (FieldSorting $s): bool => $s->getField() === 'id'),
                        'Expected export to sort by primary key field id'
                    );

                    return new EntitySearchResult(
                        ProductKeywordDictionaryDefinition::ENTITY_NAME,
                        1,
                        new EntityCollection([(new ProductKeywordDictionaryEntity())->assign(['id' => $dictId])]),
                        null,
                        $criteria,
                        $ctx
                    );
                },
            ],
            new ProductKeywordDictionaryDefinition()
        );

        $pipe = $this->createMock(AbstractPipe::class);
        $pipe->expects($this->exactly(1))->method('in')->willReturnCallback(
            static function (Config $config, array $originalRecord): iterable {
                $serializedRecord = [];

                $serializedRecord['id'] = $originalRecord['id'];

                return $serializedRecord;
            }
        );
        $pipe->expects($this->never())->method('out');

        $reader = $this->createMock(AbstractReader::class);
        $reader->expects($this->never())->method('read');

        $writer = $this->createMock(AbstractWriter::class);
        $writer->expects($this->exactly(1))->method('append')->with(
            new Config([], [], []),
            [
                'id' => $dictId,
            ],
            0
        );
        $writer->expects($this->exactly(1))->method('flush');
        $writer->expects($this->exactly(1))->method('finish');

        $importExport = new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            $eventDispatcher,
            static::createStub(Connection::class),
            $repository,
            $pipe,
            $reader,
            $writer,
            static::createStub(FileService::class),
            static::createStub(ImportStrategyService::class)
        );

        $context = Context::createDefaultContext();
        $criteria = new Criteria();

        static::assertEquals(
            (new Progress($logEntity->getId(), Progress::STATE_SUCCEEDED))->assign([
                'offset' => 1,
                'total' => 1,
                'processedRecords' => 1,
            ]),
            $importExport->export($context, $criteria, 0)
        );

        static::assertSame(1, $enrichExportCriteriaEventCount);
        static::assertSame(1, $importExportBeforeExportRecordEventCount);
    }

    public function testExportWithError(): void
    {
        $exportFileName = 'order_export.csv';
        $fileId = Uuid::randomHex();
        $profileId = Uuid::randomHex();
        $invalidRecordsLogId = Uuid::randomHex();

        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
            'state' => Progress::STATE_PROGRESS,
            'fileId' => $fileId,
            'profileId' => $profileId,
            'file' => (new ImportExportFileEntity())->assign([
                'id' => $fileId,
                'path' => 'tests/unit/Core/Content/ImportExport/fixtures/' . $exportFileName,
                'originalName' => $exportFileName,
                'expireDate' => new \DateTimeImmutable(),
            ]),
        ]);

        $importExportService = $this->createMock(ImportExportService::class);
        $importExportService->method('getProgress')
            ->willReturnCallback(
                static fn (string $logId, int $offset): Progress => new Progress($logId, Progress::STATE_PROGRESS)
            );
        $importExportService->expects($this->exactly(1))->method('prepareExport')
            ->willReturnCallback(
                static fn () => (new ImportExportLogEntity())->assign([
                    'id' => $invalidRecordsLogId,
                    'activity' => ImportExportLogEntity::ACTIVITY_EXPORT,
                    'state' => Progress::STATE_PROGRESS,
                    'profileId' => $profileId,
                    'fileId' => $fileId,
                    'file' => (new ImportExportFileEntity())->assign([
                        'id' => $fileId,
                        'path' => 'tests/unit/Core/Content/ImportExport/fixtures/' . $exportFileName . '_invalid',
                    ]),
                ])
            );

        $enrichExportCriteriaEventCount = 0;
        $importExportBeforeExportRecordEventCount = 0;
        $importExportExceptionExportRecordEventCount = 0;

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(
            EnrichExportCriteriaEvent::class,
            static function () use (&$enrichExportCriteriaEventCount): void {
                ++$enrichExportCriteriaEventCount;
            }
        );
        $eventDispatcher->addListener(
            ImportExportBeforeExportRecordEvent::class,
            static function () use (&$importExportBeforeExportRecordEventCount): void {
                ++$importExportBeforeExportRecordEventCount;
            }
        );
        $eventDispatcher->addListener(
            ImportExportExceptionExportRecordEvent::class,
            static function () use (&$importExportExceptionExportRecordEventCount): void {
                ++$importExportExceptionExportRecordEventCount;
            }
        );

        $repository = StaticEntityRepository::of(
            OrderCollection::class,
            [new EntitySearchResult(
                OrderDefinition::ENTITY_NAME,
                1,
                new EntityCollection([
                    (new OrderEntity())->assign(['id' => Uuid::randomHex(), 'language' => new LanguageEntity()]),
                ]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )],
            new OrderDefinition()
        );

        $pipe = $this->createMock(AbstractPipe::class);
        $pipe->expects($this->exactly(2))->method('in')->willReturnCallback(
            static function (Config $config, array $originalRecord): iterable {
                $serializedRecord = [];

                foreach ($originalRecord as $key => $value) {
                    $serializedRecord[$key] = $value;
                }

                $serializedRecord['extensions'] = '';
                $serializedRecord['translated'] = '';
                $serializedRecord['ruleIds'] = '';

                return $serializedRecord;
            }
        );
        $pipe->expects($this->never())->method('out');

        $reader = $this->createMock(AbstractReader::class);
        $reader->expects($this->never())->method('read');

        $writer = $this->createMock(AbstractWriter::class);
        $writer->expects($this->exactly(1))->method('append');
        $writer->expects($this->exactly(2))->method('flush');
        $writer->expects($this->exactly(2))->method('finish');

        $importExport = new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            $eventDispatcher,
            static::createStub(Connection::class),
            $repository,
            $pipe,
            $reader,
            $writer,
            static::createStub(FileService::class),
            static::createStub(ImportStrategyService::class)
        );

        $context = Context::createDefaultContext();
        $criteria = new Criteria();

        static::assertEquals(
            (new Progress($logEntity->getId(), Progress::STATE_FAILED))->assign([
                'offset' => 1,
                'total' => 1,
                'invalidRecordsLogId' => $invalidRecordsLogId,
                'processedRecords' => 0,
            ]),
            $importExport->export($context, $criteria, 0)
        );

        static::assertSame(1, $enrichExportCriteriaEventCount);
        static::assertSame(1, $importExportBeforeExportRecordEventCount);
        static::assertSame(1, $importExportExceptionExportRecordEventCount);
    }

    public function testExportExceptions(): void
    {
        $exportFileName = 'order_export.csv';
        $fileId = Uuid::randomHex();
        $profileId = Uuid::randomHex();
        $invalidRecordsLogId = Uuid::randomHex();
        $errorMessage = 'Foo';

        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
            'state' => Progress::STATE_PROGRESS,
            'fileId' => $fileId,
            'profileId' => $profileId,
            'file' => (new ImportExportFileEntity())->assign([
                'id' => $fileId,
                'path' => 'tests/unit/Core/Content/ImportExport/fixtures/' . $exportFileName,
                'originalName' => $exportFileName,
                'expireDate' => new \DateTimeImmutable(),
            ]),
        ]);

        $importExportService = $this->createMock(ImportExportService::class);
        $importExportService->method('getProgress')
            ->willReturnCallback(
                static fn (string $logId, int $offset): Progress => new Progress($logId, Progress::STATE_PROGRESS)
            );
        $importExportService->expects($this->exactly(1))->method('prepareExport')
            ->willReturnCallback(
                static fn () => (new ImportExportLogEntity())->assign([
                    'id' => $invalidRecordsLogId,
                    'activity' => ImportExportLogEntity::ACTIVITY_EXPORT,
                    'state' => Progress::STATE_PROGRESS,
                    'profileId' => $profileId,
                    'fileId' => $fileId,
                    'file' => (new ImportExportFileEntity())->assign([
                        'id' => $fileId,
                        'path' => 'tests/unit/Core/Content/ImportExport/fixtures/' . $exportFileName . '_invalid',
                    ]),
                ])
            );

        $importExportBeforeExportRecordEventCount = 0;

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(
            ImportExportBeforeExportRecordEvent::class,
            static function () use (&$importExportBeforeExportRecordEventCount): void {
                ++$importExportBeforeExportRecordEventCount;
            }
        );

        $pipe = $this->createMock(AbstractPipe::class);
        $pipe->expects($this->exactly(1))->method('in')->willReturnCallback(
            static function (Config $config, iterable $originalRecord) use ($errorMessage): iterable {
                static::assertSame(['_error' => $errorMessage], $originalRecord);

                $serializedRecord = [];

                foreach ($originalRecord as $key => $value) {
                    $serializedRecord[$key] = $value;
                }

                return $serializedRecord;
            }
        );
        $pipe->expects($this->never())->method('out');

        $reader = $this->createMock(AbstractReader::class);
        $reader->expects($this->never())->method('read');

        $writer = $this->createMock(AbstractWriter::class);
        $writer->expects($this->exactly(1))->method('append')->with(
            new Config([], [], []),
            ['_error' => $errorMessage],
            0
        );
        $writer->expects($this->exactly(1))->method('flush');
        $writer->expects($this->exactly(1))->method('finish');

        $repository = StaticEntityRepository::of(OrderCollection::class, [], new OrderDefinition());

        $importExport = new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            $eventDispatcher,
            static::createStub(Connection::class),
            $repository,
            $pipe,
            $reader,
            $writer,
            static::createStub(FileService::class),
            static::createStub(ImportStrategyService::class)
        );

        $context = Context::createDefaultContext();

        static::assertEquals(
            (new Progress($logEntity->getId(), Progress::STATE_FAILED))->assign([
                'offset' => 0,
                'total' => null,
                'invalidRecordsLogId' => $invalidRecordsLogId,
                'processedRecords' => 0,
            ]),
            $importExport->exportExceptions($context, [['_error' => $errorMessage]])
        );

        static::assertSame(1, $importExportBeforeExportRecordEventCount);
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('userDefaultProvider')]
    public function testImportAddsUserDefaultOnlyForMissingValues(array $row, string $expected): void
    {
        $mapping = ['key' => 'active', 'mappedKey' => 'active', 'useDefaultValue' => true, 'defaultValue' => '1'];

        $pipedRows = [];
        $pipe = static::createStub(AbstractPipe::class);
        $pipe->method('out')->willReturnCallback(static function (Config $config, array $row) use (&$pipedRows): iterable {
            $pipedRows[] = $row;

            yield 'id' => 'id1';
        });

        $importStrategyService = static::createStub(ImportStrategyService::class);
        $importStrategyService->method('import')->willReturn(new ImportResult([], []));
        $importStrategyService->method('commit')->willReturn(new ImportResult([], []));

        $this->createImportExport([$row], $mapping, $pipe, $importStrategyService)->import(Context::createDefaultContext());

        static::assertCount(1, $pipedRows);
        static::assertSame($expected, $pipedRows[0]['active']);
    }

    public static function userDefaultProvider(): \Generator
    {
        yield 'zero is a value' => [['id' => 'id1', 'active' => '0'], '0'];
        yield 'empty cell gets default' => [['id' => 'id1', 'active' => ''], '1'];
        yield 'missing column gets default' => [['id' => 'id1'], '1'];
    }

    public function testImportAcceptsZeroForUserRequiredField(): void
    {
        $mapping = ['key' => 'active', 'mappedKey' => 'active', 'requiredByUser' => true];

        $pipe = static::createStub(AbstractPipe::class);
        $pipe->method('out')->willReturn(['id' => 'id1', 'active' => false]);

        $importStrategyService = $this->createMock(ImportStrategyService::class);
        $importStrategyService->expects($this->once())
            ->method('import')
            ->with(static::anything(), ['id' => 'id1', 'active' => '0'])
            ->willReturn(new ImportResult([], []));
        $importStrategyService->method('commit')->willReturn(new ImportResult([], []));

        $this->createImportExport([['id' => 'id1', 'active' => '0']], $mapping, $pipe, $importStrategyService)
            ->import(Context::createDefaultContext());
    }

    private function createImportExportForCleanupTest(
        string $activity,
        EventDispatcher $eventDispatcher,
        Connection $connection,
        AbstractReader $reader,
    ): ImportExport {
        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
            'activity' => $activity,
            'state' => Progress::STATE_PROGRESS,
            'file' => (new ImportExportFileEntity())->assign([
                'originalName' => 'customer.csv',
                'expireDate' => new \DateTimeImmutable(),
                'path' => 'foobar',
                'size' => 1337,
            ]),
            'records' => 1,
        ]);

        $importExportService = static::createStub(ImportExportService::class);
        $importExportService->method('findLog')->willReturn($logEntity);
        $importExportService->method('getProgress')
            ->willReturnCallback(static fn (): Progress => new Progress($logEntity->getId(), $logEntity->getState()));

        $importStrategyService = static::createStub(ImportStrategyService::class);
        $importStrategyService->method('import')->willReturn(new ImportResult([], []));
        $importStrategyService->method('commit')->willReturn(new ImportResult([], []));

        $pipe = static::createStub(AbstractPipe::class);
        $pipe->method('out')->willReturn([]);

        return new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            $eventDispatcher,
            $connection,
            StaticEntityRepository::of(CustomerCollection::class, [], new CustomerDefinition()),
            $pipe,
            $reader,
            static::createStub(AbstractWriter::class),
            static::createStub(FileService::class),
            $importStrategyService
        );
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, mixed> $mapping
     */
    private function createImportExport(
        array $rows,
        array $mapping,
        AbstractPipe $pipe,
        ImportStrategyService $importStrategyService
    ): ImportExport {
        $reader = static::createStub(AbstractReader::class);
        $reader->method('read')->willReturn($rows);

        $logEntity = new ImportExportLogEntity();
        $logEntity->assign([
            'id' => Uuid::randomHex(),
            'activity' => ImportExportLogEntity::ACTIVITY_IMPORT,
            'state' => Progress::STATE_PROGRESS,
            'config' => ['mapping' => [$mapping]],
            'file' => (new ImportExportFileEntity())->assign([
                'originalName' => 'product.csv',
                'expireDate' => new \DateTimeImmutable(),
                'path' => 'foobar',
                'size' => 1337,
            ]),
        ]);

        $importExportService = static::createStub(ImportExportService::class);
        $importExportService->method('findLog')->willReturn($logEntity);
        $importExportService->method('getProgress')
            ->willReturnCallback(static fn (): Progress => new Progress($logEntity->getId(), $logEntity->getState()));

        $repository = StaticEntityRepository::of(CustomerCollection::class, [], new CustomerDefinition());

        return new ImportExport(
            $importExportService,
            $logEntity,
            static::createStub(FilesystemOperator::class),
            new EventDispatcher(),
            static::createStub(Connection::class),
            $repository,
            $pipe,
            $reader,
            static::createStub(AbstractWriter::class),
            static::createStub(FileService::class),
            $importStrategyService
        );
    }
}
