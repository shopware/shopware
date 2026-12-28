<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\ProductExport\EventListener;

use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;

/**
 * @internal
 */
#[Package('inventory')]
class ProductExportEventListenerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    /**
     * @var EntityRepository<ProductExportCollection>
     */
    private EntityRepository $productExportRepository;

    private Context $context;

    private FilesystemOperator $fileSystem;

    protected function setUp(): void
    {
        $this->productExportRepository = static::getContainer()->get('product_export.repository');
        $this->context = Context::createDefaultContext();
        $this->fileSystem = static::getContainer()->get('shopware.filesystem.private');
        $this->ensureProductStream();
    }

    #[DataProvider('generateByCronjobProvider')]
    public function testEditResetsIsRunningAndDeletesTheFileOnlyWithoutScheduler(bool $generateByCronjob): void
    {
        $exportId = $this->createTestEntity('EventListenerTest.csv', $generateByCronjob);

        // Create an existing export file
        $filePath = $this->getFilePath('EventListenerTest.csv');
        $this->fileSystem->write($filePath, 'dummy');
        static::assertTrue($this->fileSystem->fileExists($filePath));

        // Mark as running to simulate stuck state
        $this->productExportRepository->update([[
            'id' => $exportId,
            'isRunning' => true,
        ]], $this->context);

        // Update an unrelated property to trigger the listener
        $this->productExportRepository->update([[
            'id' => $exportId,
            'interval' => 999,
        ]], $this->context);

        static::assertSame($generateByCronjob, $this->fileSystem->fileExists($filePath));

        $entity = $this->productExportRepository->search(new Criteria([$exportId]), $this->context)->getEntities()->first();
        static::assertNotNull($entity);
        static::assertFalse($entity->getIsRunning());
        static::assertNull($entity->getGeneratedAt());
    }

    public function testNewSchedulerExportDeletesALeftoverFileWithItsName(): void
    {
        $filePath = $this->getFilePath('EventListenerLeftover.csv');
        $this->fileSystem->write($filePath, 'deleted export');

        $this->createTestEntity('EventListenerLeftover.csv', true);

        static::assertFalse($this->fileSystem->fileExists($filePath));
    }

    public function testRenamedSchedulerExportDeletesALeftoverFileWithItsNewName(): void
    {
        $exportId = $this->createTestEntity('EventListenerRename.csv', true);

        $filePath = $this->getFilePath('EventListenerLeftover.csv');
        $this->fileSystem->write($filePath, 'deleted export');

        $this->productExportRepository->update([[
            'id' => $exportId,
            'fileName' => 'EventListenerLeftover.csv',
        ]], $this->context);

        static::assertFalse($this->fileSystem->fileExists($filePath));
    }

    /**
     * @param array<string, string> $change
     */
    #[DataProvider('urlOrFormatChangeProvider')]
    public function testSchedulerExportDeletesItsFileWhenItsUrlOrFormatChanges(array $change): void
    {
        $exportId = $this->createTestEntity('EventListenerChange.csv', true);

        $filePath = $this->getFilePath('EventListenerChange.csv');
        $this->fileSystem->write($filePath, 'feed before the change');

        $this->productExportRepository->update([['id' => $exportId, ...$change]], $this->context);

        static::assertFalse($this->fileSystem->fileExists($filePath));
    }

    public static function urlOrFormatChangeProvider(): \Generator
    {
        yield 'new access key' => [['accessKey' => 'new-access-key']];
        yield 'new encoding' => [['encoding' => ProductExportEntity::ENCODING_ISO88591]];
        yield 'new file format' => [['fileFormat' => ProductExportEntity::FILE_FORMAT_XML]];
    }

    public function testSchedulerExportDeletesItsFileWhenOneOfSeveralUpdatesInAWriteChangesTheAccessKey(): void
    {
        $exportId = $this->createTestEntity('EventListenerRepeated.csv', true);

        $filePath = $this->getFilePath('EventListenerRepeated.csv');
        $this->fileSystem->write($filePath, 'feed for the previous access key');

        $this->productExportRepository->update([
            ['id' => $exportId, 'accessKey' => 'new-access-key'],
            ['id' => $exportId, 'interval' => 999],
        ], $this->context);

        static::assertFalse($this->fileSystem->fileExists($filePath));
    }

    public function testSchedulerExportKeepsItsFileWhenItsUrlAndFormatAreSavedUnchanged(): void
    {
        $exportId = $this->createTestEntity('EventListenerUnchanged.csv', true);

        $filePath = $this->getFilePath('EventListenerUnchanged.csv');
        $this->fileSystem->write($filePath, 'current feed');

        $productExport = $this->productExportRepository->search(new Criteria([$exportId]), $this->context)->getEntities()->first();
        static::assertNotNull($productExport);

        $this->productExportRepository->update([[
            'id' => $exportId,
            'fileName' => $productExport->getFileName(),
            'accessKey' => $productExport->getAccessKey(),
            'encoding' => $productExport->getEncoding(),
            'fileFormat' => $productExport->getFileFormat(),
            'interval' => 999,
        ]], $this->context);

        static::assertTrue($this->fileSystem->fileExists($filePath));
    }

    public static function generateByCronjobProvider(): \Generator
    {
        yield 'scheduler export keeps its file' => [true];
        yield 'export without scheduler loses its file' => [false];
    }

    private function getFilePath(string $fileName): string
    {
        return \sprintf('%s/%s', static::getContainer()->getParameter('product_export.directory'), $fileName);
    }

    private function ensureProductStream(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $exists = (bool) $connection->fetchOne('SELECT COUNT(*) FROM product_stream WHERE id = UNHEX(?)', ['137b079935714281ba80b40f83f8d7eb']);
        if ($exists) {
            return;
        }

        $connection->executeStatement('
            INSERT INTO `product_stream` (`id`, `api_filter`, `invalid`, `created_at`, `updated_at`)
            VALUES
                (UNHEX(\'137B079935714281BA80B40F83F8D7EB\'), \'[]\', 0, \'2019-08-16 08:43:57.488\', NULL);
        ');
    }

    private function getSalesChannelId(): string
    {
        /** @var EntityRepository<SalesChannelCollection> $repository */
        $repository = static::getContainer()->get('sales_channel.repository');

        $id = $repository->search(new Criteria(), $this->context)->getEntities()->first()?->getId();
        static::assertIsString($id);

        return $id;
    }

    private function getSalesChannelDomain(): SalesChannelDomainEntity
    {
        /** @var EntityRepository<SalesChannelDomainCollection> $repository */
        $repository = static::getContainer()->get('sales_channel_domain.repository');

        $criteria = new Criteria();
        $criteria->addAssociation('salesChannel');

        $domainEntity = $repository->search($criteria, $this->context)->getEntities()->first();
        static::assertNotNull($domainEntity);

        return $domainEntity;
    }

    private function createTestEntity(string $filename, bool $generateByCronjob): string
    {
        $id = Uuid::randomHex();
        $this->productExportRepository->upsert([
            [
                'id' => $id,
                'fileName' => $filename,
                'accessKey' => Uuid::randomHex(),
                'encoding' => ProductExportEntity::ENCODING_UTF8,
                'fileFormat' => ProductExportEntity::FILE_FORMAT_CSV,
                'interval' => 10,
                'headerTemplate' => 'name,url',
                'bodyTemplate' => '{{ product.name }}',
                'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
                'storefrontSalesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
                'salesChannelId' => $this->getSalesChannelId(),
                'salesChannelDomainId' => $this->getSalesChannelDomain()->getId(),
                'generateByCronjob' => $generateByCronjob,
                'currencyId' => Defaults::CURRENCY,
            ],
        ], $this->context);

        return $id;
    }
}
