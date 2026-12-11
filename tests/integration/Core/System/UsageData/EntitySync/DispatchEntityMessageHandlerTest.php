<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\UsageData\EntitySync;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\FieldType\DateInterval;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Consent\Definition\BackendData;
use Shopware\Core\System\Consent\Service\ConsentService;
use Shopware\Core\System\CustomField\Aggregate\CustomFieldSet\CustomFieldSetDefinition;
use Shopware\Core\System\UsageData\EntitySync\DispatchEntityMessage;
use Shopware\Core\System\UsageData\EntitySync\DispatchEntityMessageHandler;
use Shopware\Core\System\UsageData\EntitySync\Operation;
use Shopware\Core\System\UsageData\Services\EntityDefinitionService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @internal
 */
#[Package('data-services')]
class DispatchEntityMessageHandlerTest extends TestCase
{
    use IntegrationTestBehaviour;

    private IdsCollection $idsCollection;

    private Connection $connection;

    /**
     * @var list<list<array<string, mixed>>>
     */
    private array $sentEntities = [];

    protected function setUp(): void
    {
        $client = $this->getMockHttpClient();
        $client->setResponseFactory(static function (string $method, string $url): ResponseInterface {
            if (\str_ends_with($url, '/killswitch')) {
                $body = json_encode(['killswitch' => false]);
                static::assertIsString($body);

                return new MockResponse($body);
            }

            return new MockResponse();
        });

        $this->idsCollection = new IdsCollection();
        $this->connection = static::getContainer()->get(Connection::class);

        $this->setConsentAccepted();
    }

    public function testSendsEntityDataToGateway(): void
    {
        $ids = new IdsCollection();

        $client = $this->getMockHttpClient();
        $client->setResponseFactory(static function ($method, $url, $options) use ($ids): MockResponse {
            if (\str_ends_with($url, '/killswitch')) {
                $body = json_encode(['killswitch' => false]);
                static::assertIsString($body);

                return new MockResponse($body);
            }

            $shopId = static::getContainer()->get(ShopIdProvider::class)->getShopId();
            $body = gzdecode($options['body']);
            static::assertIsString($body);

            $payload = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            $headers = array_values($options['headers']);

            static::assertSame(Request::METHOD_POST, $method);
            static::assertStringContainsString('/v1/entities', $url);
            static::assertContains('Shopware-Shop-Id: ' . $shopId, $headers);
            static::assertContains('Content-Type: application/json', $headers);

            static::assertIsArray($payload);
            static::assertArrayHasKey('operation', $payload);
            static::assertSame(Operation::CREATE->value, $payload['operation']);

            static::assertArrayHasKey('entities', $payload);
            static::assertCount(2, $payload['entities']);

            $firstProduct = $payload['entities'][0];
            static::assertIsArray($firstProduct);
            static::assertArrayHasKey('id', $firstProduct);
            static::assertSame($ids->get('test-product-1'), $firstProduct['id']);

            // product.categoriesRo are not in the usage-data-allow-list.json
            static::assertArrayNotHasKey('categoriesRo', $firstProduct);

            static::assertArrayHasKey('customFieldSets', $firstProduct);
            static::assertSame($firstProduct['customFieldSets'], [
                $ids->get('test_customFieldSet_1'),
            ]);

            $secondProduct = $payload['entities'][1];
            static::assertIsArray($secondProduct);
            static::assertArrayHasKey('id', $secondProduct);
            static::assertSame($ids->get('test-product-2'), $secondProduct['id']);

            // product.categoriesRo are not in the usage-data-allow-list.json
            static::assertArrayNotHasKey('categoriesRo', $secondProduct);

            static::assertArrayHasKey('customFieldSets', $secondProduct);
            static::assertSame($secondProduct['customFieldSets'], [
                $ids->get('test_customFieldSet_1'),
                $ids->get('test_customFieldSet_2'),
            ]);

            return new MockResponse('', ['http_code' => 200]);
        });

        $this->addProductDefinition();

        $this->createTestProduct($ids, 'test-product-1');
        $this->createTestProduct($ids, 'test-product-2');

        $this->createTestCategory($ids, 'test-category-1');
        $this->createTestCategory($ids, 'test-category-2');

        $this->insertProductCategoryTree($ids->get('test-product-1'), $ids->get('test-category-1'));
        $this->insertProductCategoryTree($ids->get('test-product-1'), $ids->get('test-category-2'));

        // product 2 only has 1 entry
        $this->insertProductCategoryTree($ids->get('test-product-2'), $ids->get('test-category-2'));

        $this->createCustomFieldSet($ids->get('test_customFieldSet_1'));
        $this->createCustomFieldSet($ids->get('test_customFieldSet_2'));

        // product 1 only has 1 entry
        $this->insertProductCustomFieldSet($ids->get('test-product-1'), $ids->get('test_customFieldSet_1'));
        $this->insertProductCustomFieldSet($ids->get('test-product-2'), $ids->get('test_customFieldSet_1'));
        $this->insertProductCustomFieldSet($ids->get('test-product-2'), $ids->get('test_customFieldSet_2'));

        $dispatchEntityMessage = new DispatchEntityMessage(
            'product',
            Operation::CREATE,
            new \DateTimeImmutable(),
            [
                ['id' => $ids->get('test-product-1')],
                ['id' => $ids->get('test-product-2')],
            ]
        );

        $messageHandler = static::getContainer()->get(DispatchEntityMessageHandler::class);
        $messageHandler($dispatchEntityMessage);
    }

    public function testSendsTranslationEntityDataToGateway(): void
    {
        $ids = new IdsCollection();

        $client = $this->getMockHttpClient();
        $client->setResponseFactory(static function ($method, $url, $options) use ($ids): MockResponse {
            if (\str_ends_with($url, '/killswitch')) {
                $body = json_encode(['killswitch' => false]);
                static::assertIsString($body);

                return new MockResponse($body);
            }

            $shopId = static::getContainer()->get(ShopIdProvider::class)->getShopId();
            $body = gzdecode($options['body']);
            static::assertIsString($body);

            $payload = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            $headers = array_values($options['headers']);

            static::assertSame(Request::METHOD_POST, $method);
            static::assertStringContainsString('/v1/entities', $url);
            static::assertContains('Shopware-Shop-Id: ' . $shopId, $headers);
            static::assertContains('Content-Type: application/json', $headers);

            static::assertIsArray($payload);
            static::assertArrayHasKey('operation', $payload);
            static::assertSame(Operation::CREATE->value, $payload['operation']);

            static::assertArrayHasKey('entities', $payload);
            static::assertCount(2, $payload['entities']);

            $firstProductTranslation = $payload['entities'][0];
            static::assertIsArray($firstProductTranslation);
            static::assertArrayNotHasKey('productVersionId', $firstProductTranslation);

            static::assertArrayHasKey('productId', $firstProductTranslation);
            static::assertSame($ids->get('test-product-3'), $firstProductTranslation['productId']);

            static::assertArrayHasKey('languageId', $firstProductTranslation);
            static::assertSame(Defaults::LANGUAGE_SYSTEM, $firstProductTranslation['languageId']);

            $secondProductTranslation = $payload['entities'][1];
            static::assertIsArray($secondProductTranslation);
            static::assertArrayNotHasKey('productVersionId', $secondProductTranslation);

            static::assertArrayHasKey('productId', $secondProductTranslation);
            static::assertSame($ids->get('test-product-4'), $secondProductTranslation['productId']);

            static::assertArrayHasKey('languageId', $secondProductTranslation);
            static::assertSame(Defaults::LANGUAGE_SYSTEM, $secondProductTranslation['languageId']);

            return new MockResponse('', ['http_code' => 200]);
        });

        $this->addProductDefinition();

        $this->createTestProduct($ids, 'test-product-3');
        $this->createTestProduct($ids, 'test-product-4');

        $dispatchEntityMessage = new DispatchEntityMessage(
            'product_translation',
            Operation::CREATE,
            new \DateTimeImmutable(),
            [
                [
                    'product_id' => $ids->get('test-product-3'),
                    'product_version_id' => Defaults::LIVE_VERSION,
                    'language_id' => Defaults::LANGUAGE_SYSTEM,
                ],
                [
                    'product_id' => $ids->get('test-product-4'),
                    'product_version_id' => Defaults::LIVE_VERSION,
                    'language_id' => Defaults::LANGUAGE_SYSTEM,
                ],
            ]
        );

        $messageHandler = static::getContainer()->get(DispatchEntityMessageHandler::class);
        $messageHandler($dispatchEntityMessage);
    }

    public function testSendsUpdatedEntityDataToGateway(): void
    {
        $ids = new IdsCollection();

        $client = $this->getMockHttpClient();
        $client->setResponseFactory(static function ($method, $url, $options): MockResponse {
            $shopId = static::getContainer()->get(ShopIdProvider::class)->getShopId();
            $body = gzdecode($options['body']);
            static::assertIsString($body);

            $payload = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            $headers = array_values($options['headers']);

            static::assertSame(Request::METHOD_POST, $method);
            static::assertContains('Shopware-Shop-Id: ' . $shopId, $headers);
            static::assertContains('Content-Type: application/json', $headers);

            static::assertIsArray($payload);
            static::assertArrayHasKey('operation', $payload);
            static::assertSame(Operation::UPDATE->value, $payload['operation']);

            static::assertArrayHasKey('entities', $payload);

            // no entities should be sent, because updated_at is in the future
            static::assertCount(0, $payload['entities']);

            return new MockResponse('', ['http_code' => 200]);
        });

        $this->addProductDefinition();

        $product = (new ProductBuilder($ids, 'test-product'))
            ->name('Testing product')
            ->price(100)
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        // update updated_at to be in the future
        $currentTime = new \DateTimeImmutable();
        $qb = $this->connection->createQueryBuilder();
        $qb->update('product')
            ->set('updated_at', ':updatedAt')
            ->setParameter('updatedAt', $currentTime->add(new DateInterval('P1D'))->format(Defaults::STORAGE_DATE_TIME_FORMAT))
            ->executeStatement();

        $dispatchEntityMessage = new DispatchEntityMessage(
            'product',
            Operation::UPDATE,
            new \DateTimeImmutable(),
            [['id' => $ids->get('test-product')]]
        );

        // message handlers are inlined
        $messageHandler = static::getContainer()->get(DispatchEntityMessageHandler::class);
        $messageHandler($dispatchEntityMessage);
    }

    public function testSendsOnlyTheRowMatchingAllColumnsOfACombinedPrimaryKey(): void
    {
        $ids = new IdsCollection();
        $this->captureSentEntities();

        $this->addProductDefinition();

        $product = (new ProductBuilder($ids, 'test-product'))
            ->name('Testing product')
            ->price(100)
            ->translation($this->getDeDeLanguageId(), 'name', 'Testprodukt')
            ->build();
        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $dispatchEntityMessage = new DispatchEntityMessage(
            'product_translation',
            Operation::CREATE,
            new \DateTimeImmutable(),
            [
                [
                    'product_id' => $ids->get('test-product'),
                    'product_version_id' => Defaults::LIVE_VERSION,
                    'language_id' => Defaults::LANGUAGE_SYSTEM,
                ],
            ]
        );

        $messageHandler = static::getContainer()->get(DispatchEntityMessageHandler::class);
        $messageHandler($dispatchEntityMessage);

        static::assertCount(1, $this->sentEntities);
        static::assertCount(1, $this->sentEntities[0]);
        static::assertSame($ids->get('test-product'), $this->sentEntities[0][0]['productId']);
        static::assertSame(Defaults::LANGUAGE_SYSTEM, $this->sentEntities[0][0]['languageId']);
    }

    public function testCreateOperationOnlySendsEntitiesNotUpdatedAfterTheCollectUntilDate(): void
    {
        $ids = new IdsCollection();
        $this->captureSentEntities();

        $this->addProductDefinition();

        $this->createTestProduct($ids, 'never-updated-product');
        $this->createTestProduct($ids, 'updated-later-product');

        $this->connection->executeStatement(
            'UPDATE `product` SET `updated_at` = NULL WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($ids->get('never-updated-product'))],
        );
        $this->connection->executeStatement(
            'UPDATE `product` SET `updated_at` = :updatedAt WHERE `id` = :id',
            [
                'updatedAt' => (new \DateTimeImmutable())->add(new DateInterval('P1D'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'id' => Uuid::fromHexToBytes($ids->get('updated-later-product')),
            ],
        );

        $dispatchEntityMessage = new DispatchEntityMessage(
            'product',
            Operation::CREATE,
            new \DateTimeImmutable(),
            [
                ['id' => $ids->get('never-updated-product')],
                ['id' => $ids->get('updated-later-product')],
            ]
        );

        $messageHandler = static::getContainer()->get(DispatchEntityMessageHandler::class);
        $messageHandler($dispatchEntityMessage);

        static::assertCount(1, $this->sentEntities);
        static::assertSame([$ids->get('never-updated-product')], array_column($this->sentEntities[0], 'id'));
    }

    public function testHandleDeletionOfEntities(): void
    {
        $firstEntity = $this->insertEntityDeletionEntry($this->idsCollection->get('product-entity-deletion-1'));
        $secondEntity = $this->insertEntityDeletionEntry($this->idsCollection->get('product-entity-deletion-2'));

        $client = $this->getMockHttpClient();
        $client->setResponseFactory(static function ($method, $url, $options) use ($firstEntity, $secondEntity): MockResponse {
            $shopId = static::getContainer()->get(ShopIdProvider::class)->getShopId();
            $body = gzdecode($options['body']);
            static::assertIsString($body);

            $payload = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            $headers = array_values($options['headers']);

            static::assertSame(Request::METHOD_POST, $method);
            static::assertContains('Shopware-Shop-Id: ' . $shopId, $headers);
            static::assertContains('Content-Type: application/json', $headers);

            static::assertIsArray($payload);
            static::assertArrayHasKey('operation', $payload);
            static::assertSame(Operation::DELETE->value, $payload['operation']);

            static::assertArrayHasKey('entities', $payload);
            static::assertCount(2, $payload['entities']);
            static::assertSame([
                json_decode($firstEntity['entity_ids'], true),
                json_decode($secondEntity['entity_ids'], true),
            ], $payload['entities']);

            return new MockResponse('', ['http_code' => 200]);
        });

        $this->addProductDefinition();

        $dispatchEntityMessage = new DispatchEntityMessage(
            'product',
            Operation::DELETE,
            new \DateTimeImmutable(),
            [
                ['id' => Uuid::fromBytesToHex($firstEntity['id'])],
                ['id' => Uuid::fromBytesToHex($secondEntity['id'])],
            ]
        );

        // message handlers are inlined
        $messageHandler = static::getContainer()->get(DispatchEntityMessageHandler::class);
        $messageHandler($dispatchEntityMessage);
    }

    private function captureSentEntities(): void
    {
        $this->getMockHttpClient()->setResponseFactory(function (string $method, string $url, array $options): ResponseInterface {
            if (\str_ends_with($url, '/killswitch')) {
                return new MockResponse(json_encode(['killswitch' => false], \JSON_THROW_ON_ERROR));
            }

            $body = gzdecode($options['body']);
            static::assertIsString($body);
            $payload = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            static::assertIsArray($payload);
            static::assertIsList($payload['entities']);

            /** @var list<array<string, mixed>> $entities */
            $entities = $payload['entities'];
            $this->sentEntities[] = $entities;

            return new MockResponse('', ['http_code' => 200]);
        });
    }

    private function addProductDefinition(): void
    {
        $entityDefinitionService = static::getContainer()->get(EntityDefinitionService::class);
        $entityDefinitionService->addEntityDefinition(static::getContainer()->get(ProductDefinition::class));
        $entityDefinitionService->addEntityDefinition(static::getContainer()->get(CategoryDefinition::class));
        $entityDefinitionService->addEntityDefinition(static::getContainer()->get(CustomFieldSetDefinition::class));
    }

    /**
     * @return array{id: string, entity_name: string, entity_ids: string, deleted_at: string}
     */
    private function insertEntityDeletionEntry(string $id): array
    {
        $data = [
            'id' => Uuid::fromHexToBytes($id),
            'entity_name' => 'product_category',
            'entity_ids' => json_encode(['product_id' => Uuid::randomHex(), 'category_id' => Uuid::randomHex()], \JSON_THROW_ON_ERROR),
            'deleted_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];

        $this->connection->insert('usage_data_entity_deletion', $data);

        return $data;
    }

    private function createTestProduct(IdsCollection $idsCollection, string $productNumber): void
    {
        $product = (new ProductBuilder($idsCollection, $productNumber))
            ->name('Testing product')
            ->price(100)
            ->translation(Defaults::LANGUAGE_SYSTEM, 'title', 'my awesome product')
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());
    }

    private function createTestCategory(IdsCollection $idsCollection, string $categoryName): void
    {
        static::getContainer()->get('category.repository')
            ->create([['id' => $idsCollection->get($categoryName), 'name' => $categoryName]], Context::createDefaultContext());
    }

    private function insertProductCategoryTree(string $productId, string $categoryId): void
    {
        $this->connection->insert('product_category_tree', [
            'product_id' => Uuid::fromHexToBytes($productId),
            'category_id' => Uuid::fromHexToBytes($categoryId),
            'product_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'category_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
        ], [
            'product_id' => ParameterType::BINARY,
            'category_id' => ParameterType::BINARY,
            'product_version_id' => ParameterType::BINARY,
            'category_version_id' => ParameterType::BINARY,
        ]);
    }

    private function insertProductCustomFieldSet(string $productId, string $customFieldSetId): void
    {
        $this->connection->insert('product_custom_field_set', [
            'product_id' => Uuid::fromHexToBytes($productId),
            'custom_field_set_id' => Uuid::fromHexToBytes($customFieldSetId),
            'product_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
        ], [
            'product_id' => ParameterType::BINARY,
            'custom_field_set_id' => ParameterType::BINARY,
            'product_version_id' => ParameterType::BINARY,
        ]);
    }

    private function createCustomFieldSet(string $id): void
    {
        $repo = static::getContainer()->get('custom_field_set.repository');

        $firstCustomFieldsId = Uuid::randomHex();
        $secondCustomFieldsId = Uuid::randomHex();

        $attributeSet = [
            'id' => $id,
            'name' => 'test_set',
            'config' => ['description' => 'test set'],
            'customFields' => [
                [
                    'id' => $firstCustomFieldsId,
                    'name' => 'test_field_' . $firstCustomFieldsId,
                    'type' => 'int',
                ],
                [
                    'id' => $secondCustomFieldsId,
                    'name' => 'test_field_' . $secondCustomFieldsId,
                    'type' => 'string',
                ],
            ],
            'relations' => [
                [
                    'entityName' => 'product',
                ],
                [
                    'entityName' => 'order',
                ],
            ],
        ];
        $repo->create([$attributeSet], Context::createDefaultContext());
    }

    private function setConsentAccepted(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM consent_state WHERE name = :name AND identifier = :identifier',
            ['name' => BackendData::NAME, 'identifier' => 'system']
        );

        $this->connection->executeStatement(
            'INSERT INTO consent_state (id, name, identifier, state, actor, updated_at)
            VALUES (:id, :name, :identifier, :state, :actor, :updatedAt)',
            [
                'id' => Uuid::randomBytes(),
                'name' => BackendData::NAME,
                'identifier' => 'system',
                'state' => 'accepted',
                'actor' => 'test',
                'updatedAt' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
            ['id' => ParameterType::BINARY]
        );

        static::getContainer()->get(ConsentService::class)->reset();
    }

    private function getMockHttpClient(): MockHttpClient
    {
        $client = static::getContainer()->get('shopware.usage_data.gateway.client');
        static::assertInstanceOf(MockHttpClient::class, $client);

        return $client;
    }
}
