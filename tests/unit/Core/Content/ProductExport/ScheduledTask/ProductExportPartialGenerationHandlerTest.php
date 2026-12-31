<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\ScheduledTask;

use Doctrine\DBAL\Connection;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGeneration;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGenerationHandler;
use Shopware\Core\Content\ProductExport\Service\PartialProductExportStorage;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandler;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportGeneratorInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportRendererInterface;
use Shopware\Core\Content\ProductExport\Struct\ExportBehavior;
use Shopware\Core\Content\ProductExport\Struct\ProductExportResult;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\AbstractTranslator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportPartialGenerationHandler::class)]
class ProductExportPartialGenerationHandlerTest extends TestCase
{
    private const FEED_PATH = 'export/feed.xml';

    private const CHUNK_DIRECTORY = 'export/feed.xml.chunks';

    private const RUN_ID = '018f6f36d2a0413497b334c53c53cc6f';

    private Context $context;

    private ProductExportEntity $productExport;

    /**
     * @var StaticEntityRepository<ProductExportCollection>
     */
    private StaticEntityRepository $productExportRepository;

    private Filesystem $fileSystem;

    private PartialProductExportStorage $partialStorage;

    private MockClock $clock;

    private CollectingMessageBus $messageBus;

    private Connection&Stub $connection;

    private bool $isRunning = true;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->productExport = $this->createProductExport();
        $this->productExportRepository = new StaticEntityRepository([
            new ProductExportCollection([$this->productExport]),
        ]);

        $this->clock = new MockClock();
        $this->createPartialStorage(new InMemoryFilesystemAdapter());
        $this->messageBus = new CollectingMessageBus();
        $this->connection = static::createStub(Connection::class);
        $this->connection->method('fetchOne')->willReturnCallback(fn (): string => $this->isRunning ? '1' : '0');
        $this->connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure());
    }

    public function testExportFinishedWithinOneWorkUnitIsWrittenDirectlyWithoutChunks(): void
    {
        $generator = $this->createGenerator([
            new ProductExportResult('<item>1</item>', [], offset: 100, hasNextBatch: true),
            new ProductExportResult('<item>2</item>', [], offset: 200, hasNextBatch: true),
            new ProductExportResult('<item>3</item>', [], offset: 250, hasNextBatch: false),
        ]);

        $this->createHandler($generator, workUnitSeconds: 20)->__invoke($this->createMessage(offset: 0));

        static::assertSame('<feed><item>1</item><item>2</item><item>3</item></feed>', $this->fileSystem->read(self::FEED_PATH));
        static::assertSame([0, 100, 200], $generator->requestedOffsets);
        static::assertFalse($this->fileSystem->directoryExists(self::CHUNK_DIRECTORY));
        static::assertSame([], $this->messageBus->getMessages());

        static::assertCount(2, $this->productExportRepository->updates);
        $running = $this->productExportRepository->updates[0][0];
        static::assertTrue($running['isRunning']);
        static::assertInstanceOf(\DateTimeInterface::class, $running['nextGenerationAt']);
        $finished = $this->productExportRepository->updates[1][0];
        static::assertFalse($finished['isRunning']);
        static::assertInstanceOf(\DateTimeInterface::class, $finished['generatedAt']);
    }

    public function testExhaustedWorkUnitStoresChunkWithItsCursorsAndDispatchesContinuation(): void
    {
        $generator = $this->createGenerator(
            [
                new ProductExportResult('<item>1</item>', [], offset: 100, hasNextBatch: true),
                new ProductExportResult('<item>2</item>', [], offset: 200, hasNextBatch: true),
                new ProductExportResult('<item>3</item>', [], offset: 300, hasNextBatch: true),
            ],
            secondsPerBatch: 15,
        );

        $this->createHandler($generator, workUnitSeconds: 20)->__invoke($this->createMessage(offset: 0));

        // The budget is only checked between batches: the second batch starts inside the budget, the third does not
        static::assertSame([0, 100], $generator->requestedOffsets);
        static::assertFalse($this->fileSystem->fileExists(self::FEED_PATH));

        $messages = $this->messageBus->getMessages();
        static::assertCount(1, $messages);
        $next = $messages[0]->getMessage();
        static::assertInstanceOf(ProductExportPartialGeneration::class, $next);
        static::assertNotNull($next->getRunId());
        $chunk = \sprintf('%s/%s/00000000000000000000-00000000000000000200-28', self::CHUNK_DIRECTORY, $next->getRunId());
        static::assertSame([$chunk], $this->listChunks());
        static::assertSame('<item>1</item><item>2</item>', $this->fileSystem->read($chunk));
        static::assertSame(200, $next->getOffset());
        static::assertSame($this->productExport->getId(), $next->getProductExportId());
        static::assertSame($this->productExport->getSalesChannelId(), $next->getSalesChannelId());

        static::assertCount(1, $this->productExportRepository->updates);
        static::assertTrue($this->productExportRepository->updates[0][0]['isRunning']);
    }

    public function testLastWorkUnitAssemblesStoredChunksIntoTheFeedAndRemovesThem(): void
    {
        $this->fileSystem->write(self::CHUNK_DIRECTORY . '/' . self::RUN_ID . '/00000000000000000000-00000000000000000100-14', '<item>1</item>');
        $this->fileSystem->write(self::CHUNK_DIRECTORY . '/' . self::RUN_ID . '/00000000000000000100-00000000000000000200-14', '<item>2</item>');
        $generator = $this->createGenerator([
            new ProductExportResult('<item>3</item>', [], offset: 250, hasNextBatch: false),
        ]);

        $this->createHandler($generator, workUnitSeconds: 20)->__invoke($this->createMessage(offset: 200));

        static::assertSame('<feed><item>1</item><item>2</item><item>3</item></feed>', $this->fileSystem->read(self::FEED_PATH));
        static::assertSame([], $this->listChunks());
        static::assertSame([], $this->messageBus->getMessages());

        // A continuation keeps the schedule of the run
        static::assertCount(1, $this->productExportRepository->updates);
        static::assertArrayNotHasKey('nextGenerationAt', $this->productExportRepository->updates[0][0]);
    }

    public function testContinuationIsDispatchedWhenTheFilesystemClosesTheStream(): void
    {
        $this->createPartialStorage(new class extends InMemoryFilesystemAdapter {
            public function writeStream(string $path, $contents, Config $config): void
            {
                parent::writeStream($path, $contents, $config);

                fclose($contents);
            }
        });
        $generator = $this->createGenerator([
            new ProductExportResult('<item>1</item>', [], offset: 100, hasNextBatch: true),
        ]);

        $this->createHandler($generator, workUnitSeconds: 0)->__invoke($this->createMessage(offset: 0));

        static::assertCount(1, $this->listChunks());
        static::assertCount(1, $this->messageBus->getMessages());
    }

    /**
     * @param list<array{int, int}> $deliveries first and last offset of each handled message
     */
    #[DataProvider('redeliveryProvider')]
    public function testRedeliveredMessageThatEndsElsewherePublishesEveryProductOnce(array $deliveries): void
    {
        $this->productExportRepository = new StaticEntityRepository(array_fill(0, \count($deliveries), new ProductExportCollection([$this->productExport])));

        $runId = null;
        foreach ($deliveries as [$startOffset, $endOffset]) {
            $results = [];
            for ($offset = $startOffset; $offset < $endOffset; $offset += 100) {
                $results[] = new ProductExportResult("<item>$offset</item>", [], offset: $offset + 100, hasNextBatch: $offset < 300);
            }

            $generator = $this->createGenerator($results, secondsPerBatch: 1);
            $this->createHandler($generator, workUnitSeconds: \count($results))->__invoke($this->createMessage($startOffset, $runId));

            $next = ($this->messageBus->getMessages()[0] ?? null)?->getMessage();
            $runId = $next instanceof ProductExportPartialGeneration ? $next->getRunId() : null;
        }

        static::assertSame('<feed><item>0</item><item>100</item><item>200</item><item>300</item></feed>', $this->fileSystem->read(self::FEED_PATH));
    }

    public static function redeliveryProvider(): \Generator
    {
        yield 'redelivery renders more batches' => [[[0, 100], [100, 200], [200, 300], [100, 300], [300, 400]]];
        yield 'redelivery renders fewer batches' => [[[0, 100], [100, 300], [100, 200], [300, 400]]];
    }

    public function testContinuationOfAnEndedRunRendersNothingAndRemovesItsChunks(): void
    {
        $this->isRunning = false;
        $this->fileSystem->write(self::CHUNK_DIRECTORY . '/' . self::RUN_ID . '/00000000000000000000-00000000000000000200-14', '<item>1</item>');
        $generator = $this->createGenerator([]);

        $this->createHandler($generator, workUnitSeconds: 20)->__invoke($this->createMessage(offset: 200));

        static::assertSame([], $generator->requestedOffsets);
        static::assertFalse($this->fileSystem->fileExists(self::FEED_PATH));
        static::assertSame([], $this->messageBus->getMessages());
        static::assertSame([], $this->productExportRepository->updates);
        static::assertSame([], $this->listChunks());
    }

    public function testRunThatEndedDuringItsLastWorkUnitRemovesItsChunks(): void
    {
        $this->fileSystem->write(self::CHUNK_DIRECTORY . '/' . self::RUN_ID . '/00000000000000000000-00000000000000000200-14', '<item>1</item>');
        $generator = static::createStub(ProductExportGeneratorInterface::class);
        $generator->method('generate')->willReturnCallback(function (): ProductExportResult {
            $this->isRunning = false;

            return new ProductExportResult('<item>2</item>', [], offset: 300, hasNextBatch: false);
        });

        $this->createHandler($generator, workUnitSeconds: 0)->__invoke($this->createMessage(offset: 200));

        static::assertFalse($this->fileSystem->fileExists(self::FEED_PATH));
        static::assertSame([], $this->listChunks());
    }

    public function testWorkUnitStopsBetweenBatchesWhenTheRunHasEnded(): void
    {
        $this->isRunning = false;
        $generator = $this->createGenerator([
            new ProductExportResult('<item>1</item>', [], offset: 100, hasNextBatch: true),
        ]);

        $this->createHandler($generator, workUnitSeconds: 20)->__invoke($this->createMessage(offset: 0));

        static::assertSame([0], $generator->requestedOffsets);
        static::assertFalse($this->fileSystem->fileExists(self::FEED_PATH));
    }

    public function testRunThatEndedDuringItsLastBatchIsNotPublished(): void
    {
        $this->isRunning = false;
        $this->fileSystem->write(self::FEED_PATH, '<feed><item>old</item></feed>');
        $generator = $this->createGenerator([
            new ProductExportResult('<item>1</item>', [], offset: 100, hasNextBatch: false),
        ]);

        $this->createHandler($generator, workUnitSeconds: 0)->__invoke($this->createMessage(offset: 0));

        static::assertSame('<feed><item>old</item></feed>', $this->fileSystem->read(self::FEED_PATH));
        static::assertCount(1, $this->productExportRepository->updates);
    }

    public function testExportStaysUnfinishedWhenTheFileHandlerDoesNotFinalize(): void
    {
        $fileHandler = static::createStub(ProductExportFileHandlerInterface::class);
        $fileHandler->method('getFilePath')->willReturn(self::FEED_PATH);
        $fileHandler->method('finalizePartialProductExport')->willReturn(false);
        $this->partialStorage = new PartialProductExportStorage($this->fileSystem, $fileHandler);
        $generator = $this->createGenerator([
            new ProductExportResult('<item>1</item>', [], offset: 100, hasNextBatch: false),
        ]);

        $this->createHandler($generator, workUnitSeconds: 0)->__invoke($this->createMessage(offset: 0));

        static::assertCount(1, $this->productExportRepository->updates);
        static::assertTrue($this->productExportRepository->updates[0][0]['isRunning']);
    }

    public function testNewRunDiscardsChunksOfAnAbortedRun(): void
    {
        $this->fileSystem->write(self::CHUNK_DIRECTORY . '/' . self::RUN_ID . '/00000000000000000500-00000000000000000600-18', '<item>stale</item>');
        $generator = $this->createGenerator([
            new ProductExportResult('<item>1</item>', [], offset: 100, hasNextBatch: false),
        ]);

        $this->createHandler($generator, workUnitSeconds: 20)->__invoke($this->createMessage(offset: 0));

        static::assertSame('<feed><item>1</item></feed>', $this->fileSystem->read(self::FEED_PATH));
        static::assertSame([], $this->listChunks());
    }

    public function testZeroSecondWorkUnitRendersOneBatchPerMessage(): void
    {
        $generator = $this->createGenerator([
            new ProductExportResult('<item>1</item>', [], offset: 100, hasNextBatch: true),
        ]);

        $this->createHandler($generator, workUnitSeconds: 0)->__invoke($this->createMessage(offset: 0));

        static::assertSame([0], $generator->requestedOffsets);
        static::assertCount(1, $this->listChunks());
        static::assertStringEndsWith('/00000000000000000000-00000000000000000100-14', $this->listChunks()[0]);
        static::assertCount(1, $this->messageBus->getMessages());
    }

    public function testFirstBatchWithoutProductsReplacesTheFeedWithAnEmptyOne(): void
    {
        $this->fileSystem->write(self::FEED_PATH, '<feed><item>old</item></feed>');
        $generator = $this->createGenerator([new ProductExportResult('', [])]);

        $this->createHandler($generator, workUnitSeconds: 0)->__invoke($this->createMessage(offset: 0));

        static::assertSame('<feed></feed>', $this->fileSystem->read(self::FEED_PATH));
        static::assertSame([], $this->messageBus->getMessages());

        static::assertCount(2, $this->productExportRepository->updates);
        static::assertTrue($this->productExportRepository->updates[0][0]['isRunning']);
        static::assertFalse($this->productExportRepository->updates[1][0]['isRunning']);
        static::assertInstanceOf(\DateTimeInterface::class, $this->productExportRepository->updates[1][0]['generatedAt']);
    }

    public function testExportWithoutResultIsFinalizedWithHeaderAndFooter(): void
    {
        $generator = $this->createGenerator([null]);

        $this->createHandler($generator, workUnitSeconds: 20)->__invoke($this->createMessage(offset: 0));

        static::assertSame('<feed></feed>', $this->fileSystem->read(self::FEED_PATH));
        static::assertSame([], $this->messageBus->getMessages());
    }

    private function createPartialStorage(FilesystemAdapter $adapter): void
    {
        $this->fileSystem = new Filesystem($adapter);
        $this->partialStorage = new PartialProductExportStorage(
            $this->fileSystem,
            new ProductExportFileHandler($this->fileSystem, 'export', $this->clock)
        );
    }

    /**
     * @param list<ProductExportResult|null> $results
     */
    private function createGenerator(array $results, int $secondsPerBatch = 0): ProductExportGeneratorStub
    {
        return new ProductExportGeneratorStub($results, $this->clock, $secondsPerBatch);
    }

    private function createHandler(ProductExportGeneratorInterface $generator, int $workUnitSeconds): ProductExportPartialGenerationHandler
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($this->productExport->getSalesChannelId());
        $salesChannel->setTypeId(Defaults::SALES_CHANNEL_TYPE_STOREFRONT);

        $salesChannelContext = static::createConfiguredStub(SalesChannelContext::class, [
            'getSalesChannel' => $salesChannel,
            'getContext' => $this->context,
        ]);

        $salesChannelContextFactory = static::createStub(AbstractSalesChannelContextFactory::class);
        $salesChannelContextFactory->method('create')->willReturn($salesChannelContext);

        $salesChannelContextService = static::createStub(SalesChannelContextServiceInterface::class);
        $salesChannelContextService->method('get')->willReturn($salesChannelContext);

        $renderer = static::createStub(ProductExportRendererInterface::class);
        $renderer->method('renderHeader')->willReturn('<feed>');
        $renderer->method('renderFooter')->willReturn('</feed>');

        $languageLocaleProvider = static::createStub(LanguageLocaleCodeProvider::class);
        $languageLocaleProvider->method('getLocaleForLanguageId')->willReturn('en-GB');

        return new ProductExportPartialGenerationHandler(
            $generator,
            $salesChannelContextFactory,
            $this->productExportRepository,
            $this->partialStorage,
            $this->messageBus,
            $renderer,
            static::createStub(AbstractTranslator::class),
            $salesChannelContextService,
            static::createStub(SalesChannelContextPersister::class),
            $this->connection,
            $languageLocaleProvider,
            $this->clock,
            $workUnitSeconds,
        );
    }

    private function createMessage(int $offset, ?string $runId = self::RUN_ID): ProductExportPartialGeneration
    {
        return new ProductExportPartialGeneration(
            $this->productExport->getId(),
            $this->productExport->getSalesChannelId(),
            $offset,
            $runId
        );
    }

    /**
     * @return array<string>
     */
    private function listChunks(): array
    {
        return $this->fileSystem
            ->listContents(self::CHUNK_DIRECTORY, true)
            ->filter(static fn (StorageAttributes $attributes): bool => $attributes->isFile())
            ->map(static fn (StorageAttributes $attributes): string => $attributes->path())
            ->toArray();
    }

    private function createProductExport(): ProductExportEntity
    {
        $productExport = new ProductExportEntity();
        $productExport->setId('018f6f36d2a0413497b334c53c53cc6d');
        $productExport->setSalesChannelId('018f6f36d2a0413497b334c53c53cc6e');
        $productExport->setStorefrontSalesChannelId('018f6f36d2a0413497b334c53c53cc6e');
        $productExport->setCurrencyId(Defaults::CURRENCY);
        $productExport->setInterval(300);
        $productExport->setFileName('feed.xml');

        $domain = new SalesChannelDomainEntity();
        $domain->setLanguageId(Defaults::LANGUAGE_SYSTEM);
        $domain->setCurrencyId(Defaults::CURRENCY);
        $productExport->setSalesChannelDomain($domain);

        return $productExport;
    }
}

/**
 * Returns the configured batch results in order and lets the given number of seconds pass for each batch.
 *
 * @internal
 */
class ProductExportGeneratorStub implements ProductExportGeneratorInterface
{
    /**
     * @var list<int>
     */
    public array $requestedOffsets = [];

    /**
     * @param list<ProductExportResult|null> $results
     */
    public function __construct(
        private array $results,
        private readonly MockClock $clock,
        private readonly int $secondsPerBatch,
    ) {
    }

    public function generate(ProductExportEntity $productExport, ExportBehavior $exportBehavior): ?ProductExportResult
    {
        TestCase::assertTrue($exportBehavior->batchMode());
        TestCase::assertFalse($exportBehavior->generateHeader());
        TestCase::assertFalse($exportBehavior->generateFooter());
        TestCase::assertTrue($exportBehavior->allowEmpty());

        $this->requestedOffsets[] = $exportBehavior->offset();
        $this->clock->sleep($this->secondsPerBatch);

        TestCase::assertNotSame([], $this->results, 'The handler requested more batches than expected');

        return array_shift($this->results);
    }
}
