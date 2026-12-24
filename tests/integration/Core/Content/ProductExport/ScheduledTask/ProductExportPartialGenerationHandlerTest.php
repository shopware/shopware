<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\ProductExport\ScheduledTask;

use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGeneration;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGenerationHandler;
use Shopware\Core\Content\ProductExport\Service\PartialProductExportStorage;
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

    private Context $context;

    private string $exportId;

    protected function setUp(): void
    {
        $this->productExportRepository = static::getContainer()->get('product_export.repository');
        $this->connection = static::getContainer()->get(Connection::class);
        $this->fileSystem = static::getContainer()->get('shopware.filesystem.private');
        $this->context = Context::createDefaultContext();
        $this->exportId = $this->createProductExport();
    }

    public function testRunOfSeveralMessagesPublishesTheCompleteFeed(): void
    {
        static::assertSame([0, 100, 200], $this->consume($this->createMessage()));

        static::assertSame("header\nABCfooter\n", $this->fileSystem->read('export/PartialTestexport.csv'));
        static::assertFalse($this->fileSystem->directoryExists('export/PartialTestexport.csv.chunks'));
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

    public function testHeartbeatIsRefreshedBetweenTheBatchesOfOneMessage(): void
    {
        $heartbeats = [];
        $renderedOffsets = $this->consume($this->createMessage(), function (int $offset) use (&$heartbeats): void {
            $id = Uuid::fromHexToBytes($this->exportId);
            $heartbeats[$offset] = $this->connection->fetchOne('SELECT `updated_at` FROM `product_export` WHERE `id` = :id', ['id' => $id]);
            $this->connection->update('product_export', ['updated_at' => '2000-01-01 00:00:00.000'], ['id' => $id]);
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
        $generator = static::createStub(ProductExportGeneratorInterface::class);
        $generator->method('generate')->willReturnCallback(
            static function (ProductExportEntity $productExport, ExportBehavior $behavior) use (&$renderedOffsets, $onBatch): ProductExportResult {
                $renderedOffsets[] = $behavior->offset();
                if ($onBatch !== null) {
                    $onBatch($behavior->offset());
                }
                [$content, $nextOffset] = self::BATCHES[$behavior->offset()];

                return new ProductExportResult($content, [], offset: $nextOffset ?? 250, hasNextBatch: $nextOffset !== null);
            }
        );

        do {
            $messageBus = new CollectingMessageBus();
            $this->createHandler($generator, $messageBus, $workUnitSeconds)->__invoke($message);

            $message = ($messageBus->getMessages()[0] ?? null)?->getMessage();
        } while ($message instanceof ProductExportPartialGeneration);

        return $renderedOffsets;
    }

    private function createHandler(ProductExportGeneratorInterface $generator, CollectingMessageBus $messageBus, int $workUnitSeconds): ProductExportPartialGenerationHandler
    {
        return new ProductExportPartialGenerationHandler(
            $generator,
            static::getContainer()->get(SalesChannelContextFactory::class),
            $this->productExportRepository,
            static::getContainer()->get(PartialProductExportStorage::class),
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
