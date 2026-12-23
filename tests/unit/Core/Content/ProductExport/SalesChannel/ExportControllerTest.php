<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\SalesChannel;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\Event\ProductExportLoggingEvent;
use Shopware\Core\Content\ProductExport\Exception\ExportNotGeneratedException;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\SalesChannel\ExportController;
use Shopware\Core\Content\ProductExport\Service\ProductExporterInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ExportController::class)]
class ExportControllerTest extends TestCase
{
    private const FILE_PATH = 'export/feed.xml';

    private Filesystem $fileSystem;

    private EventDispatcher $eventDispatcher;

    /**
     * @var StaticEntityRepository<ProductExportCollection>
     */
    private StaticEntityRepository $productExportRepository;

    protected function setUp(): void
    {
        $this->fileSystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->eventDispatcher = new EventDispatcher();
    }

    public function testCronjobExportWithoutFileIsNotGeneratedInTheRequest(): void
    {
        $exporter = $this->createMock(ProductExporterInterface::class);
        $exporter->expects($this->never())->method('export');

        $controller = $this->createController($exporter, $this->createExport(generateByCronjob: true, interval: 3600));

        $logLevels = [];
        $this->eventDispatcher->addListener(
            ProductExportLoggingEvent::class,
            static function (ProductExportLoggingEvent $event) use (&$logLevels): void {
                $logLevels[] = $event->getLogLevel();
            }
        );

        try {
            $controller->index($this->createRequest());
            static::fail('The request should fail while the cron export has no file.');
        } catch (ExportNotGeneratedException) {
        }

        static::assertSame([Level::Warning], $logLevels);
        static::assertSame([], $this->productExportRepository->updates);
    }

    public function testCronjobExportWhoseFileIsGoneIsGeneratedByTheNextScheduledRun(): void
    {
        $exporter = $this->createMock(ProductExporterInterface::class);
        $exporter->expects($this->never())->method('export');

        $productExport = $this->createExport(generateByCronjob: true, interval: 3600);
        $productExport->setGeneratedAt(new \DateTimeImmutable('-1 hour'));

        $controller = $this->createController($exporter, $productExport);

        try {
            $controller->index($this->createRequest());
            static::fail('The request should fail while the cron export has no file.');
        } catch (ExportNotGeneratedException) {
        }

        static::assertSame(
            [[['id' => $productExport->getId(), 'generatedAt' => null, 'nextGenerationAt' => null]]],
            $this->productExportRepository->updates
        );
    }

    public function testCronjobExportServesTheGeneratedFile(): void
    {
        $this->fileSystem->write(self::FILE_PATH, '<generated-by-cronjob/>');

        $exporter = $this->createMock(ProductExporterInterface::class);
        $exporter->expects($this->never())->method('export');

        $response = $this->createController($exporter, $this->createExport(generateByCronjob: true, interval: 3600))
            ->index($this->createRequest());

        static::assertSame('<generated-by-cronjob/>', $response->getContent());
    }

    public function testExportWithoutCronjobIsGeneratedWhenTheFileIsMissing(): void
    {
        $response = $this->createController(
            $this->createGeneratingExporter(),
            $this->createExport(generateByCronjob: false, interval: 3600)
        )->index($this->createRequest());

        static::assertSame('<generated-in-request/>', $response->getContent());
    }

    public function testLiveExportIsGeneratedOnEveryRequest(): void
    {
        $this->fileSystem->write(self::FILE_PATH, '<previous/>');

        $response = $this->createController(
            $this->createGeneratingExporter(),
            $this->createExport(generateByCronjob: true, interval: 0)
        )->index($this->createRequest());

        static::assertSame('<generated-in-request/>', $response->getContent());
    }

    private function createController(ProductExporterInterface $exporter, ProductExportEntity $productExport): ExportController
    {
        $fileHandler = static::createStub(ProductExportFileHandlerInterface::class);
        $fileHandler->method('getFilePath')->willReturn(self::FILE_PATH);

        $contextFactory = static::createStub(AbstractSalesChannelContextFactory::class);
        $contextFactory->method('create')->willReturn(Generator::generateSalesChannelContext());

        $this->productExportRepository = new StaticEntityRepository([new ProductExportCollection([$productExport])]);

        return new ExportController(
            $exporter,
            $fileHandler,
            $this->fileSystem,
            $this->eventDispatcher,
            $this->productExportRepository,
            $contextFactory,
            new MockClock(),
        );
    }

    private function createGeneratingExporter(): ProductExporterInterface
    {
        $exporter = $this->createMock(ProductExporterInterface::class);
        $exporter->expects($this->once())
            ->method('export')
            ->willReturnCallback(function (): void {
                $this->fileSystem->write(self::FILE_PATH, '<generated-in-request/>');
            });

        return $exporter;
    }

    private function createExport(bool $generateByCronjob, int $interval): ProductExportEntity
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId(Uuid::randomHex());
        $domain->setSalesChannelId(TestDefaults::SALES_CHANNEL);

        $productExport = new ProductExportEntity();
        $productExport->setId(Uuid::randomHex());
        $productExport->setFileName('feed.xml');
        $productExport->setFileFormat(ProductExportEntity::FILE_FORMAT_XML);
        $productExport->setEncoding(ProductExportEntity::ENCODING_UTF8);
        $productExport->setGenerateByCronjob($generateByCronjob);
        $productExport->setInterval($interval);
        $productExport->setSalesChannelDomain($domain);

        return $productExport;
    }

    private function createRequest(): Request
    {
        return new Request([], [], ['fileName' => 'feed.xml', 'accessKey' => 'access-key']);
    }
}
