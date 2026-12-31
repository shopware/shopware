<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\ProductExport\ScheduledTask;

use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGeneration;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGenerationHandler;
use Shopware\Core\Content\ProductExport\Service\PartialProductExportStorage;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportGeneratorInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportRenderer;
use Shopware\Core\Content\ProductExport\Struct\ExportBehavior;
use Shopware\Core\Content\ProductExport\Struct\ProductExportResult;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('inventory')]
class ProductExportPartialGenerationHandlerTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const BATCHES = [
        0 => ['A', 100],
        100 => ['B', 200],
        200 => ['C', null],
    ];

    /**
     * @var EntityRepository<ProductExportCollection>
     */
    private EntityRepository $productExportRepository;

    private Connection $connection;

    private FilesystemOperator $fileSystem;

    private PartialProductExportStorage $partialStorage;

    private Context $context;

    private string $exportId;

    protected function setUp(): void
    {
        $this->productExportRepository = static::getContainer()->get('product_export.repository');
        $this->connection = static::getContainer()->get(Connection::class);
        $this->fileSystem = static::getContainer()->get('shopware.filesystem.private');
        $this->partialStorage = static::getContainer()->get(PartialProductExportStorage::class);
        $this->context = Context::createDefaultContext();
        $this->exportId = $this->createProductExport();
    }

    public function testRunOfSeveralMessagesPublishesTheCompleteFeed(): void
    {
        static::assertSame([0, 100, 200], $this->consume($this->createMessage()));

        static::assertSame("header\nABCfooter\n", $this->fileSystem->read('export/PartialTestexport.csv'));
        static::assertSame([], $this->listChunks());
        static::assertFalse($this->getProductExport()->getIsRunning());
        static::assertNotNull($this->getProductExport()->getGeneratedAt());
    }

    public function testEditStopsTheRunAndTheNextRunPublishesTheCompleteFeed(): void
    {
        $this->fileSystem->write('export/PartialTestexport.csv', 'published');

        $renderedOffsets = $this->consume($this->createMessage(), function (int $offset): void {
            if ($offset === 100) {
                $this->productExportRepository->update([['id' => $this->exportId, 'headerTemplate' => 'edited']], $this->context);
            }
        });

        static::assertSame([0, 100], $renderedOffsets);
        static::assertSame([], $this->listChunks());
        static::assertSame('published', $this->fileSystem->read('export/PartialTestexport.csv'));
        static::assertFalse($this->getProductExport()->getIsRunning());
        static::assertNull($this->getProductExport()->getGeneratedAt());

        static::assertSame([0, 100, 200], $this->consume($this->createMessage()));
        static::assertSame("edited\nABCfooter\n", $this->fileSystem->read('export/PartialTestexport.csv'));
    }

    public function testEditDuringTheLastBatchKeepsThePublishedFeed(): void
    {
        $this->fileSystem->write('export/PartialTestexport.csv', 'published');

        $this->consume($this->createMessage(), function (int $offset): void {
            if ($offset === 200) {
                $this->productExportRepository->update([['id' => $this->exportId, 'headerTemplate' => 'edited']], $this->context);
            }
        });

        static::assertSame('published', $this->fileSystem->read('export/PartialTestexport.csv'));
        static::assertFalse($this->getProductExport()->getIsRunning());
        static::assertNull($this->getProductExport()->getGeneratedAt());
    }

    public function testRunThatWasReplacedDuringItsLastBatchLeavesTheFeedToTheNewRun(): void
    {
        $this->fileSystem->write('export/PartialTestexport.csv', 'published');

        $newRun = null;
        $this->consume($this->createMessage(), function (int $offset) use (&$newRun): void {
            if ($offset === 200) {
                $this->productExportRepository->update([['id' => $this->exportId, 'headerTemplate' => 'edited']], $this->context);
                $newRun = $this->handle($this->createMessage(), $this->createGenerator());
            }
        });

        static::assertSame('published', $this->fileSystem->read('export/PartialTestexport.csv'));
        static::assertTrue($this->getProductExport()->getIsRunning());
        static::assertNull($this->getProductExport()->getGeneratedAt());

        static::assertInstanceOf(ProductExportPartialGeneration::class, $newRun);
        $this->consume($newRun);

        static::assertSame("edited\nABCfooter\n", $this->fileSystem->read('export/PartialTestexport.csv'));
        static::assertNotNull($this->getProductExport()->getGeneratedAt());
    }

    public function testRunThatWasReplacedBetweenItsBatchesLeavesNoChunksBehind(): void
    {
        $newRun = null;
        $renderedOffsets = $this->consume($this->createMessage(), function (int $offset) use (&$newRun): void {
            if ($offset === 100) {
                $newRun = $this->handle($this->createMessage(), $this->createGenerator());
            }
        });

        static::assertSame([0, 100], $renderedOffsets);
        static::assertCount(1, $this->listChunks());

        static::assertInstanceOf(ProductExportPartialGeneration::class, $newRun);
        $this->consume($newRun);

        static::assertSame("header\nABCfooter\n", $this->fileSystem->read('export/PartialTestexport.csv'));
        static::assertSame([], $this->listChunks());
    }

    public function testEditWhileTheFeedIsPublishedKeepsTheExportDue(): void
    {
        $fileHandler = static::createStub(ProductExportFileHandlerInterface::class);
        $fileHandler->method('getFilePath')->willReturn('export/PartialTestexport.csv');
        $fileHandler->method('finalizePartialProductExport')->willReturnCallback(function (): bool {
            $this->productExportRepository->update([['id' => $this->exportId, 'headerTemplate' => 'edited']], $this->context);

            return true;
        });
        $this->partialStorage = new PartialProductExportStorage($this->fileSystem, $fileHandler);

        $this->consume($this->createMessage());

        static::assertNull($this->getProductExport()->getGeneratedAt());
        static::assertFalse($this->getProductExport()->getIsRunning());
    }

    public function testSavingUnchangedValuesDoesNotStopTheRun(): void
    {
        $renderedOffsets = $this->consume($this->createMessage(), function (int $offset): void {
            if ($offset === 100) {
                $this->productExportRepository->update([[
                    'id' => $this->exportId,
                    'interval' => 300,
                    'headerTemplate' => 'header',
                    'generateByCronjob' => true,
                    'currencyId' => Defaults::CURRENCY,
                ]], $this->context);
            }
        });

        static::assertSame([0, 100, 200], $renderedOffsets);
        static::assertSame("header\nABCfooter\n", $this->fileSystem->read('export/PartialTestexport.csv'));
        static::assertNotNull($this->getProductExport()->getGeneratedAt());
    }

    public function testRunIsStoppedWhenOnlyTheFirstOfTwoUpdatesInOneWriteChangesTheExport(): void
    {
        $renderedOffsets = $this->consume($this->createMessage(), function (int $offset): void {
            if ($offset === 100) {
                $this->productExportRepository->update([
                    ['id' => $this->exportId, 'headerTemplate' => 'edited'],
                    ['id' => $this->exportId, 'interval' => 300],
                ], $this->context);
            }
        });

        static::assertSame([0, 100], $renderedOffsets);
        static::assertFalse($this->getProductExport()->getIsRunning());
    }

    /**
     * @deprecated tag:v6.8.0 - Remove together with the cumulative `.partial` files
     */
    public function testRunStartedBeforeTheUpdateIsContinuedWithoutARunId(): void
    {
        $this->connection->update('product_export', ['is_running' => 1], ['id' => Uuid::fromHexToBytes($this->exportId)]);
        $this->fileSystem->write('export/PartialTestexport.csv.partial', 'A');

        static::assertSame([100, 200], $this->consume(new ProductExportPartialGeneration($this->exportId, TestDefaults::SALES_CHANNEL, 100)));

        static::assertSame("header\nABCfooter\n", $this->fileSystem->read('export/PartialTestexport.csv'));
    }

    public function testHeartbeatIsRefreshedBetweenTheBatchesOfOneMessage(): void
    {
        $heartbeats = [];
        $renderedOffsets = $this->consume($this->createMessage(), function (int $offset) use (&$heartbeats): void {
            $id = Uuid::fromHexToBytes($this->exportId);
            $heartbeats[$offset] = $this->connection->fetchOne('SELECT `run_heartbeat_at` FROM `product_export` WHERE `id` = :id', ['id' => $id]);
            $this->connection->update('product_export', ['run_heartbeat_at' => '2000-01-01 00:00:00.000'], ['id' => $id]);
        }, 3600);

        static::assertSame([0, 100, 200], $renderedOffsets);
        static::assertCount(3, $heartbeats);
        foreach ($heartbeats as $heartbeat) {
            static::assertGreaterThan('2001-01-01', $heartbeat);
        }
    }

    /**
     * Handles the message and all its continuations.
     *
     * @param (\Closure(int): void)|null $onBatch
     *
     * @return list<int> the offsets of the rendered batches
     */
    private function consume(ProductExportPartialGeneration $message, ?\Closure $onBatch = null, int $workUnitSeconds = 0): array
    {
        $renderedOffsets = [];
        $generator = $this->createGenerator(static function (int $offset) use (&$renderedOffsets, $onBatch): void {
            $renderedOffsets[] = $offset;
            if ($onBatch !== null) {
                $onBatch($offset);
            }
        });

        do {
            $message = $this->handle($message, $generator, $workUnitSeconds);
        } while ($message instanceof ProductExportPartialGeneration);

        return $renderedOffsets;
    }

    private function handle(ProductExportPartialGeneration $message, ProductExportGeneratorInterface $generator, int $workUnitSeconds = 0): ?object
    {
        $messageBus = new CollectingMessageBus();
        $this->createHandler($generator, $messageBus, $workUnitSeconds)->__invoke($message);

        return ($messageBus->getMessages()[0] ?? null)?->getMessage();
    }

    /**
     * @param (\Closure(int): void)|null $onBatch
     */
    private function createGenerator(?\Closure $onBatch = null): ProductExportGeneratorInterface
    {
        $generator = static::createStub(ProductExportGeneratorInterface::class);
        $generator->method('generate')->willReturnCallback(
            static function (ProductExportEntity $productExport, ExportBehavior $behavior) use ($onBatch): ProductExportResult {
                if ($onBatch !== null) {
                    $onBatch($behavior->offset());
                }
                [$content, $nextOffset] = self::BATCHES[$behavior->offset()];

                return new ProductExportResult($content, [], offset: $nextOffset ?? 250, hasNextBatch: $nextOffset !== null);
            }
        );

        return $generator;
    }

    private function createHandler(ProductExportGeneratorInterface $generator, CollectingMessageBus $messageBus, int $workUnitSeconds): ProductExportPartialGenerationHandler
    {
        return new ProductExportPartialGenerationHandler(
            $generator,
            static::getContainer()->get(SalesChannelContextFactory::class),
            $this->productExportRepository,
            $this->partialStorage,
            $messageBus,
            static::getContainer()->get(ProductExportRenderer::class),
            static::getContainer()->get(Translator::class),
            static::getContainer()->get(SalesChannelContextService::class),
            static::getContainer()->get(SalesChannelContextPersister::class),
            $this->connection,
            static::getContainer()->get(LanguageLocaleCodeProvider::class),
            new NativeClock(),
            $workUnitSeconds,
        );
    }

    /**
     * @return array<string>
     */
    private function listChunks(): array
    {
        return $this->fileSystem
            ->listContents('export/PartialTestexport.csv.chunks', true)
            ->filter(static fn (StorageAttributes $attributes): bool => $attributes->isFile())
            ->map(static fn (StorageAttributes $attributes): string => $attributes->path())
            ->toArray();
    }

    private function createMessage(): ProductExportPartialGeneration
    {
        return new ProductExportPartialGeneration($this->exportId, TestDefaults::SALES_CHANNEL);
    }

    private function getProductExport(): ProductExportEntity
    {
        $productExport = $this->productExportRepository->search(new Criteria([$this->exportId]), $this->context)->getEntities()->first();
        static::assertNotNull($productExport);

        return $productExport;
    }

    private function createProductExport(): string
    {
        $id = Uuid::randomHex();
        $domainId = Uuid::randomHex();

        /** @var EntityRepository<SalesChannelDomainCollection> $domainRepository */
        $domainRepository = static::getContainer()->get('sales_channel_domain.repository');
        $domainRepository->create([[
            'id' => $domainId,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
            'url' => 'http://partial-export.test',
        ]], $this->context);

        $this->productExportRepository->create([[
            'id' => $id,
            'fileName' => 'PartialTestexport.csv',
            'accessKey' => Uuid::randomHex(),
            'encoding' => ProductExportEntity::ENCODING_UTF8,
            'fileFormat' => ProductExportEntity::FILE_FORMAT_CSV,
            'interval' => 300,
            'headerTemplate' => 'header',
            'bodyTemplate' => 'body',
            'footerTemplate' => 'footer',
            'productStream' => ['name' => 'Partial export', 'filters' => []],
            'storefrontSalesChannelId' => TestDefaults::SALES_CHANNEL,
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'salesChannelDomainId' => $domainId,
            'generateByCronjob' => true,
            'currencyId' => Defaults::CURRENCY,
        ]], $this->context);

        return $id;
    }
}
