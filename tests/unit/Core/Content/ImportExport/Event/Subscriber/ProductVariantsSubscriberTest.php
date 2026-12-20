<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ImportExport\Event\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ImportExport\Event\ImportExportAfterImportRecordEvent;
use Shopware\Core\Content\ImportExport\Event\Subscriber\ProductVariantsSubscriber;
use Shopware\Core\Content\ImportExport\Struct\Config;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Api\Sync\SyncResult;
use Shopware\Core\Framework\Api\Sync\SyncServiceInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(ProductVariantsSubscriber::class)]
class ProductVariantsSubscriberTest extends TestCase
{
    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
    }

    public function testReturnsEarlyForNonProductSourceEntity(): void
    {
        $event = $this->createEvent('category');

        $this->createSubscriber()->onAfterImportRecord($event);
    }

    public function testReturnsEarlyForNonStringVariants(): void
    {
        $event = $this->createEvent(ProductDefinition::ENTITY_NAME, ['variants' => ['size: M']]);

        $this->createSubscriber()->onAfterImportRecord($event);
    }

    public function testReturnsEarlyForEmptyVariants(): void
    {
        $event = $this->createEvent(ProductDefinition::ENTITY_NAME, ['variants' => '']);

        $this->createSubscriber()->onAfterImportRecord($event);
    }

    public function testReturnsEarlyWhenWrittenEventsAreMissing(): void
    {
        $result = $this->createMock(EntityWrittenContainerEvent::class);
        $result->expects($this->once())->method('getEvents')->willReturn(null);
        $event = $this->createEvent(ProductDefinition::ENTITY_NAME, result: $result);

        $this->createSubscriber()->onAfterImportRecord($event);
    }

    public function testReturnsEarlyWhenNoProductWasWritten(): void
    {
        $writtenEvent = new EntityWrittenEvent('category', [], $this->context);
        $event = $this->createEvent(
            ProductDefinition::ENTITY_NAME,
            result: new EntityWrittenContainerEvent($this->context, new NestedEventCollection([$writtenEvent]), [])
        );

        $this->createSubscriber()->onAfterImportRecord($event);
    }

    public function testReturnsEarlyWhenProductWriteResultsAreEmpty(): void
    {
        $writtenEvent = new EntityWrittenEvent(ProductDefinition::ENTITY_NAME, [], $this->context);
        $event = $this->createEvent(
            ProductDefinition::ENTITY_NAME,
            result: new EntityWrittenContainerEvent($this->context, new NestedEventCollection([$writtenEvent]), []),
            record: ['id' => Uuid::randomHex()]
        );

        $this->createSubscriber()->onAfterImportRecord($event);
    }

    public function testCreatesProductVariantsAndConfiguratorSettings(): void
    {
        $parentId = Uuid::randomHex();
        $groupId = Uuid::randomHex();
        $mediumOptionId = Uuid::randomHex();
        $largeOptionId = Uuid::randomHex();

        $groupRepository = StaticEntityRepository::of(PropertyGroupCollection::class, [[$groupId]]);
        $optionRepository = StaticEntityRepository::of(PropertyGroupOptionCollection::class, [[$mediumOptionId], [$largeOptionId]]);

        $mediumSettingId = Uuid::randomHex();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('transactional')->willReturnCallback(static fn (\Closure $func) => $func($connection));
        $connection->method('fetchAllAssociative')->willReturn([
            ['id' => Uuid::fromHexToBytes($mediumSettingId), 'property_group_option_id' => Uuid::fromHexToBytes($mediumOptionId)],
        ]);
        $connection->method('executeStatement')->willReturn(1);

        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->willReturnCallback(function (array $operations, Context $context) use ($parentId, $groupId, $mediumOptionId, $largeOptionId, $mediumSettingId): SyncResult {
                static::assertSame($this->context, $context);
                static::assertCount(2, $operations);
                static::assertInstanceOf(SyncOperation::class, $operations[0]);
                static::assertInstanceOf(SyncOperation::class, $operations[1]);
                static::assertSame(ProductDefinition::ENTITY_NAME, $operations[0]->getEntity());
                static::assertSame(ProductConfiguratorSettingDefinition::ENTITY_NAME, $operations[1]->getEntity());
                $firstOperationPayload = $operations[0]->getPayload();
                $secondOperationPayload = $operations[1]->getPayload();
                static::assertCount(2, $firstOperationPayload);
                static::assertCount(2, $secondOperationPayload);

                $mediumOption = $firstOperationPayload[0];
                self::assertSame($parentId, $mediumOption['parentId']);
                self::assertSame('parent.0', $mediumOption['productNumber']);
                self::assertSame($mediumOptionId, $mediumOption['options'][0]['id']);
                self::assertSame('M', $mediumOption['options'][0]['name']);
                self::assertSame($groupId, $mediumOption['options'][0]['group']['id']);
                self::assertSame('size', $mediumOption['options'][0]['group']['name']);

                $largeOption = $firstOperationPayload[1];
                self::assertSame($parentId, $largeOption['parentId']);
                self::assertSame($largeOptionId, $largeOption['options'][0]['id']);
                self::assertSame('L', $largeOption['options'][0]['name']);
                self::assertSame($groupId, $largeOption['options'][0]['group']['id']);
                self::assertSame('size', $largeOption['options'][0]['group']['name']);

                $mediumConfiguratorSetting = $secondOperationPayload[0];
                self::assertSame($mediumSettingId, $mediumConfiguratorSetting['id']);
                self::assertSame($parentId, $mediumConfiguratorSetting['productId']);
                self::assertSame($mediumOptionId, $mediumConfiguratorSetting['optionId']);

                $largeConfiguratorSetting = $secondOperationPayload[1];
                self::assertSame(Uuid::fromStringToHex($parentId . '.' . $largeOptionId . '_configurator'), $largeConfiguratorSetting['id']);
                self::assertSame($parentId, $largeConfiguratorSetting['productId']);
                self::assertSame($largeOptionId, $largeConfiguratorSetting['optionId']);

                return new SyncResult([]);
            });

        $subscriber = new ProductVariantsSubscriber($syncService, $connection, $groupRepository, $optionRepository);
        $otherWriteResult = new EntityWriteResult(
            Uuid::randomHex(),
            ['productNumber' => 'other'],
            ProductDefinition::ENTITY_NAME,
            EntityWriteResult::OPERATION_INSERT
        );
        $writeResult = new EntityWriteResult(
            $parentId,
            ['productNumber' => 'parent'],
            ProductDefinition::ENTITY_NAME,
            EntityWriteResult::OPERATION_INSERT
        );
        $event = $this->createEvent(
            ProductDefinition::ENTITY_NAME,
            ['variants' => 'size: M, L'],
            new EntityWrittenContainerEvent(
                $this->context,
                new NestedEventCollection([
                    new EntityWrittenEvent(ProductDefinition::ENTITY_NAME, [$otherWriteResult, $writeResult], $this->context),
                ]),
                []
            ),
            ['id' => $parentId]
        );

        $subscriber->onAfterImportRecord($event);
    }

    public function testDeletesAreScopedToContextVersion(): void
    {
        $draftVersionId = Uuid::randomHex();
        $draftVersionBytes = Uuid::fromHexToBytes($draftVersionId);
        $draftContext = $this->context->createWithVersionId($draftVersionId);

        $parentId = Uuid::randomHex();
        $groupId = Uuid::randomHex();
        $mediumOptionId = Uuid::randomHex();

        $groupRepository = StaticEntityRepository::of(PropertyGroupCollection::class, [[$groupId]]);
        $optionRepository = StaticEntityRepository::of(PropertyGroupOptionCollection::class, [[$mediumOptionId]]);

        $executedStatements = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('transactional')->willReturnCallback(static fn (\Closure $func) => $func($connection));
        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->with(
                'SELECT `id`, `property_group_option_id` FROM `product_configurator_setting` WHERE `product_id` = :parentId AND `version_id` = :versionId AND `product_version_id` = :productVersionId',
                [
                    'parentId' => Uuid::fromHexToBytes($parentId),
                    'versionId' => $draftVersionBytes,
                    'productVersionId' => $draftVersionBytes,
                ],
                [
                    'parentId' => ParameterType::BINARY,
                    'versionId' => ParameterType::BINARY,
                    'productVersionId' => ParameterType::BINARY,
                ]
            )
            ->willReturn([]);
        $connection->expects($this->exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $params = [], array $types = []) use (&$executedStatements): int {
                $executedStatements[] = ['sql' => $sql, 'params' => $params, 'types' => $types];

                return 1;
            });

        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->with(static::anything(), $draftContext, static::anything())
            ->willReturn(new SyncResult([]));

        $subscriber = new ProductVariantsSubscriber($syncService, $connection, $groupRepository, $optionRepository);
        $writeResult = new EntityWriteResult(
            $parentId,
            ['productNumber' => 'parent'],
            ProductDefinition::ENTITY_NAME,
            EntityWriteResult::OPERATION_INSERT
        );
        $event = new ImportExportAfterImportRecordEvent(
            new EntityWrittenContainerEvent(
                $draftContext,
                new NestedEventCollection([
                    new EntityWrittenEvent(ProductDefinition::ENTITY_NAME, [$writeResult], $draftContext),
                ]),
                []
            ),
            ['id' => $parentId],
            ['variants' => 'size: M'],
            new Config([], ['sourceEntity' => ProductDefinition::ENTITY_NAME], []),
            $draftContext,
        );

        $subscriber->onAfterImportRecord($event);

        static::assertCount(2, $executedStatements);

        static::assertSame(
            'DELETE FROM `product_option` WHERE `product_id` IN (:ids) AND `product_version_id` = :versionId;',
            $executedStatements[0]['sql']
        );
        static::assertSame($draftVersionBytes, $executedStatements[0]['params']['versionId']);
        static::assertSame(
            ['ids' => ArrayParameterType::BINARY, 'versionId' => ParameterType::BINARY],
            $executedStatements[0]['types']
        );

        static::assertSame(
            'DELETE FROM `product_configurator_setting` WHERE `product_id` = :parentId AND `version_id` = :versionId AND `product_version_id` = :productVersionId AND `property_group_option_id` NOT IN (:optionIds);',
            $executedStatements[1]['sql']
        );
        static::assertSame(Uuid::fromHexToBytes($parentId), $executedStatements[1]['params']['parentId']);
        static::assertSame($draftVersionBytes, $executedStatements[1]['params']['versionId']);
        static::assertSame($draftVersionBytes, $executedStatements[1]['params']['productVersionId']);
        static::assertSame(
            [
                'parentId' => ParameterType::BINARY,
                'versionId' => ParameterType::BINARY,
                'productVersionId' => ParameterType::BINARY,
                'optionIds' => ArrayParameterType::BINARY,
            ],
            $executedStatements[1]['types']
        );
    }

    private function createSubscriber(): ProductVariantsSubscriber
    {
        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->never())->method('sync');
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactional');

        return new ProductVariantsSubscriber(
            $syncService,
            $connection,
            static::createStub(EntityRepository::class),
            static::createStub(EntityRepository::class),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $record
     */
    private function createEvent(
        string $sourceEntity,
        array $row = ['variants' => 'size: M'],
        ?EntityWrittenContainerEvent $result = null,
        array $record = []
    ): ImportExportAfterImportRecordEvent {
        return new ImportExportAfterImportRecordEvent(
            $result ?? new EntityWrittenContainerEvent($this->context, new NestedEventCollection(), []),
            $record,
            $row,
            new Config([], ['sourceEntity' => $sourceEntity], []),
            $this->context,
        );
    }
}
