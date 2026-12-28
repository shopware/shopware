<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ImportExport\Strategy\Import;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Content\ImportExport\Event\ImportExportAfterImportBatchEvent;
use Shopware\Core\Content\ImportExport\Event\ImportExportAfterImportRecordEvent;
use Shopware\Core\Content\ImportExport\Event\ImportExportExceptionImportRecordEvent;
use Shopware\Core\Content\ImportExport\Strategy\Import\BatchImportStrategy;
use Shopware\Core\Content\ImportExport\Struct\Config;
use Shopware\Core\Content\ImportExport\Struct\Progress;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(BatchImportStrategy::class)]
class BatchImportStrategyTest extends ImportStrategyTestCase
{
    private BatchImportStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->strategy = new BatchImportStrategy(
            $this->eventDispatcher,
            $this->repository
        );
    }

    public function testImport(): void
    {
        $context = Context::createDefaultContext();
        $progress = new Progress('logId', Progress::STATE_PROGRESS);
        $config = new Config([], [], []);

        $this->repository->expects($this->never())->method('upsert');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        $result = $this->strategy->import(['some' => 'data'], [], $config, $progress, $context);

        static::assertSame([], $result->results);
        static::assertSame([], $result->failedRecords);
    }

    /**
     * @param non-empty-string $method
     */
    #[DataProvider('importProvider')]
    public function testSuccessfulCommit(Config $config, string $method): void
    {
        $context = Context::createDefaultContext();
        $progress = new Progress('logId', Progress::STATE_PROGRESS);

        $this->strategy->import(['some' => 'data'], [], $config, $progress, $context);
        $this->strategy->import(['some' => 'data'], [], $config, $progress, $context);

        $writeResult = new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection(), []);

        $this->repository->expects($this->once())->method($method)->willReturn($writeResult);
        $this->eventDispatcher->expects($this->exactly(3))->method('dispatch');

        $progress = new Progress('logId', Progress::STATE_PROGRESS);

        $result = $this->strategy->commit($config, $progress, $context);

        static::assertSame([$writeResult], $result->results);
        static::assertSame([], $result->failedRecords);
        static::assertSame(2, $progress->getProcessedRecords());
    }

    public function testFailedCommit(): void
    {
        $config = new Config(
            mapping: [],
            parameters: [
                'createEntities' => true,
                'updateEntities' => false,
            ],
            updateBy: []
        );

        $context = Context::createDefaultContext();
        $progress = new Progress('logId', Progress::STATE_PROGRESS);

        $this->strategy->import(['some' => 'data'], [], $config, $progress, $context);
        $this->strategy->import(['some' => 'data'], [], $config, $progress, $context);

        $writeResult = new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection(), []);

        $this->repository->expects($this->exactly(3))->method('create')->willReturnCallback(
            static function () use ($writeResult): EntityWrittenContainerEvent {
                static $counter = 0;
                if ($counter++ < 2) {
                    throw new \Exception('Error');
                }

                return $writeResult;
            }
        );

        $this->eventDispatcher->expects($this->exactly(3))
            ->method('dispatch')
            ->with(static::logicalOr(
                static::isInstanceOf(ImportExportAfterImportRecordEvent::class),
                static::isInstanceOf(ImportExportExceptionImportRecordEvent::class),
                static::isInstanceOf(ImportExportAfterImportBatchEvent::class),
            ));

        $result = $this->strategy->commit($config, $progress, $context);

        static::assertSame([$writeResult], $result->results);
        static::assertSame([
            ['some' => 'data', '_error' => 'Error'],
        ], $result->failedRecords);
    }
}
