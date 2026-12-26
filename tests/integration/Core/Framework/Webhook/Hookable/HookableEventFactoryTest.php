<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Hookable;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Event\CustomerBeforeLoginEvent;
use Shopware\Core\Content\Flow\Dispatching\FlowFactory;
use Shopware\Core\Content\Flow\Dispatching\FlowState;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceCollection;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Test\Flow\TestFlowBusinessEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Hookable\HookableBusinessEvent;
use Shopware\Core\Framework\Webhook\Hookable\HookableEventFactory;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\Tax\TaxCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('framework')]
class HookableEventFactoryTest extends TestCase
{
    use IntegrationTestBehaviour;

    private HookableEventFactory $hookableEventFactory;

    protected function setUp(): void
    {
        $this->hookableEventFactory = static::getContainer()->get(HookableEventFactory::class);
    }

    public function testDoesNotCreateEventForConcreteBusinessEvent(): void
    {
        $factory = static::getContainer()->get(FlowFactory::class);
        $event = $factory->create(new CustomerBeforeLoginEvent(
            static::getContainer()->get(SalesChannelContextFactory::class)->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL),
            'test@example.com'
        ));
        $event->setFlowState(new FlowState());
        $hookables = $this->hookableEventFactory->createHookablesFor($event);

        static::assertCount(0, $hookables);
    }

    public function testDoesCreateHookableBusinessEvent(): void
    {
        $hookables = $this->hookableEventFactory->createHookablesFor(
            new TestFlowBusinessEvent(Context::createDefaultContext())
        );

        static::assertCount(1, $hookables);
        static::assertInstanceOf(HookableBusinessEvent::class, $hookables[0]);
    }

    public function testCreatesHookableEntityInsert(): void
    {
        $id = Uuid::randomHex();

        /** @var EntityRepository<ProductCollection> */
        $productRepository = static::getContainer()->get('product.repository');
        $writtenEvent = $this->insertProduct($id, $productRepository);

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(1, $hookables);
        $event = $hookables[0];
        static::assertSame('product.written', $event->getName());

        $payload = $event->getWebhookPayload();
        static::assertCount(1, $payload);
        $actualUpdatedFields = $payload[0]['updatedFields'];
        unset($payload[0]['updatedFields']);

        static::assertSame([[
            'entity' => 'product',
            'operation' => 'insert',
            'primaryKey' => $id,
            'versionId' => Defaults::LIVE_VERSION,
        ]], $payload);

        $expectedUpdatedFields = [
            'versionId',
            'id',
            'parentVersionId',
            'manufacturerId',
            'productManufacturerVersionId',
            'productMediaVersionId',
            'taxId',
            'stock',
            'price',
            'productNumber',
            'isCloseout',
            'purchaseSteps',
            'minPurchase',
            'shippingFree',
            'restockTime',
            'createdAt',
            'name',
        ];

        foreach ($expectedUpdatedFields as $field) {
            static::assertContains($field, $actualUpdatedFields);
        }
    }

    public function testCreatesHookableEntityUpdate(): void
    {
        $id = Uuid::randomHex();

        /** @var EntityRepository<ProductCollection> */
        $productRepository = static::getContainer()->get('product.repository');
        $this->insertProduct($id, $productRepository);

        $writtenEvent = $productRepository->upsert([
            [
                'id' => $id,
                'stock' => 99,
                'price' => [
                    [
                        'gross' => 200,
                        'net' => 250,
                        'linked' => false,
                        'currencyId' => Defaults::CURRENCY,
                    ],
                ],
            ],
        ], Context::createDefaultContext());

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(1, $hookables);
        $event = $hookables[0];
        static::assertSame('product.written', $event->getName());

        $payload = $event->getWebhookPayload();
        $actualUpdatedFields = $payload[0]['updatedFields'];
        unset($payload[0]['updatedFields']);

        static::assertSame([[
            'entity' => 'product',
            'operation' => 'update',
            'primaryKey' => $id,
            'versionId' => Defaults::LIVE_VERSION,
        ]], $payload);

        $expectedUpdatedFields = [
            'stock',
            'price',
            'updatedAt',
            'id',
            'versionId',
        ];

        foreach ($expectedUpdatedFields as $field) {
            static::assertContains($field, $actualUpdatedFields);
        }
    }

    public function testCreatesHookableEntityDelete(): void
    {
        $id = Uuid::randomHex();

        /** @var EntityRepository<ProductCollection> */
        $productRepository = static::getContainer()->get('product.repository');
        $this->insertProduct($id, $productRepository);

        $writtenEvent = $productRepository->delete([['id' => $id]], Context::createDefaultContext());

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(1, $hookables);
        $event = $hookables[0];
        static::assertSame('product.deleted', $event->getName());
        static::assertSame([[
            'entity' => 'product',
            'operation' => 'delete',
            'primaryKey' => $id,
            'versionId' => Defaults::LIVE_VERSION,
        ]], $event->getWebhookPayload());
    }

    public function testDoesNotCreateHookableNotHookableEntity(): void
    {
        $id = Uuid::randomHex();
        /** @var EntityRepository<TaxCollection> */
        $taxRepository = static::getContainer()->get('tax.repository');

        $createdEvent = $taxRepository->upsert([
            [
                'id' => $id,
                'name' => 'luxury',
                'taxRate' => '25',
            ],
        ], Context::createDefaultContext());

        static::assertCount(
            0,
            $this->hookableEventFactory->createHookablesFor($createdEvent)
        );

        $updatedEvent = $taxRepository->upsert([
            [
                'id' => $id,
                'name' => 'test update',
            ],
        ], Context::createDefaultContext());

        static::assertCount(
            0,
            $this->hookableEventFactory->createHookablesFor($updatedEvent)
        );

        $deletedEvent = $taxRepository->delete([['id' => $id]], Context::createDefaultContext());

        static::assertCount(
            0,
            $this->hookableEventFactory->createHookablesFor($deletedEvent)
        );
    }

    public function testCreatesEntityWriteForTranslationUpdate(): void
    {
        $id = Uuid::randomHex();

        /** @var EntityRepository<ProductCollection> */
        $productRepository = static::getContainer()->get('product.repository');
        $this->insertProduct($id, $productRepository);

        $writtenEvent = $productRepository->upsert([
            [
                'id' => $id,
                'name' => 'a new name',
                'description' => 'a fancy description.',
            ],
        ], Context::createDefaultContext());

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(1, $hookables);
        $event = $hookables[0];
        static::assertSame('product.written', $event->getName());

        static::assertSame([[
            'entity' => 'product',
            'operation' => 'update',
            'primaryKey' => $id,
            'updatedFields' => [
                'versionId',
                'parentVersionId',
                'productManufacturerVersionId',
                'productMediaVersionId',
                'canonicalProductVersionId',
                'cmsPageVersionId',
                'updatedAt',
                'id',
                'name',
                'description',
                'descriptionTeaser',
            ],
            'versionId' => Defaults::LIVE_VERSION,
        ]], $event->getWebhookPayload());
    }

    public function testEntityWriteHasTheVersionOfATranslationWrittenOnItsOwn(): void
    {
        $id = Uuid::randomHex();
        $context = Context::createDefaultContext();

        /** @var EntityRepository<ProductCollection> */
        $productRepository = static::getContainer()->get('product.repository');
        $this->insertProduct($id, $productRepository);
        $draftVersionId = $productRepository->createVersion($id, $context);

        $writtenEvent = static::getContainer()->get('product_translation.repository')->upsert([
            [
                'productId' => $id,
                'productVersionId' => $draftVersionId,
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'name' => 'a new name in the draft',
            ],
        ], $context);

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(1, $hookables);
        static::assertSame('product.written', $hookables[0]->getName());
        static::assertSame([[
            'entity' => 'product',
            'operation' => 'update',
            'primaryKey' => $id,
            'updatedFields' => ['name', 'updatedAt', 'versionId'],
            'versionId' => $draftVersionId,
        ]], $hookables[0]->getWebhookPayload());
    }

    public function testEntityWriteKeepsTheLiveVersionWhenADraftIsWrittenAsWell(): void
    {
        $id = Uuid::randomHex();
        $context = Context::createDefaultContext();

        /** @var EntityRepository<ProductCollection> */
        $productRepository = static::getContainer()->get('product.repository');
        $this->insertProduct($id, $productRepository);
        $draftVersionId = $productRepository->createVersion($id, $context);

        $writtenEvent = static::getContainer()->get('product_translation.repository')->upsert([
            [
                'productId' => $id,
                'productVersionId' => Defaults::LIVE_VERSION,
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'name' => 'a new live name',
            ],
            [
                'productId' => $id,
                'productVersionId' => $draftVersionId,
                'languageId' => $this->getDeDeLanguageId(),
                'name' => 'a new name in the draft',
            ],
        ], $context);

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(1, $hookables);
        static::assertSame(Defaults::LIVE_VERSION, $hookables[0]->getWebhookPayload()[0]['versionId'] ?? null);
    }

    public function testCreatesMultipleHookables(): void
    {
        $id = Uuid::randomHex();
        $productPriceId = Uuid::randomHex();

        /** @var EntityRepository<ProductCollection> */
        $productRepository = static::getContainer()->get('product.repository');
        $this->insertProduct($id, $productRepository);

        $ruleRepository = static::getContainer()->get('rule.repository');
        $ruleId = $ruleRepository->searchIds(new Criteria(), Context::createDefaultContext())->firstId();

        $writtenEvent = $productRepository->upsert([
            [
                'id' => $id,
                'name' => 'a new name',
                'description' => 'a fancy description.',
                'prices' => [
                    [
                        'id' => $productPriceId,
                        'ruleId' => $ruleId,
                        'quantityStart' => 1,
                        'price' => [
                            [
                                'gross' => 100,
                                'net' => 200,
                                'linked' => false,
                                'currencyId' => Defaults::CURRENCY,
                            ],
                        ],
                    ],
                ],
            ],
        ], Context::createDefaultContext());

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(2, $hookables);
        $event = $hookables[0];
        static::assertSame('product.written', $event->getName());

        static::assertSame([[
            'entity' => 'product',
            'operation' => 'update',
            'primaryKey' => $id,
            'updatedFields' => [
                'versionId',
                'parentVersionId',
                'productManufacturerVersionId',
                'productMediaVersionId',
                'canonicalProductVersionId',
                'cmsPageVersionId',
                'updatedAt',
                'id',
                'name',
                'description',
                'descriptionTeaser',
            ],
            'versionId' => Defaults::LIVE_VERSION,
        ]], $event->getWebhookPayload());

        $event = $hookables[1];
        static::assertSame('product_price.written', $event->getName());
        $payload = $event->getWebhookPayload();
        // the write-result field order differs between the feature-flag states; only the set is contractual
        sort($payload[0]['updatedFields']);
        static::assertSame([[
            'entity' => 'product_price',
            'operation' => 'insert',
            'primaryKey' => $productPriceId,
            'updatedFields' => [
                'createdAt',
                'id',
                'price',
                'productId',
                'productVersionId',
                'quantityStart',
                'ruleId',
                'versionId',
            ],
            'versionId' => Defaults::LIVE_VERSION,
        ]], $payload);
    }

    public function testDoesNotCreateMultipleHookablesForEmptyEvents(): void
    {
        $id = Uuid::randomHex();

        /** @var EntityRepository<ProductCollection> */
        $productRepository = static::getContainer()->get('product.repository');
        $this->insertProduct($id, $productRepository);

        $ruleRepository = static::getContainer()->get('rule.repository');
        $ruleId = $ruleRepository->searchIds(new Criteria(), Context::createDefaultContext())->firstId();

        /** @var EntityRepository<ProductPriceCollection> */
        $productPriceRepository = static::getContainer()->get('product_price.repository');
        $writtenEvent = $productPriceRepository->upsert([
            [
                'id' => $id,
                'productId' => $id,
                'ruleId' => $ruleId,
                'quantityStart' => 1,
                'price' => [
                    [
                        'gross' => 100,
                        'net' => 200,
                        'linked' => false,
                        'currencyId' => Defaults::CURRENCY,
                    ],
                ],
            ],
        ], Context::createDefaultContext());

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(1, $hookables);

        $event = $hookables[0];
        static::assertSame('product_price.written', $event->getName());
        $payload = $event->getWebhookPayload();
        // the write-result field order differs between the feature-flag states; only the set is contractual
        sort($payload[0]['updatedFields']);
        static::assertSame([[
            'entity' => 'product_price',
            'operation' => 'insert',
            'primaryKey' => $id,
            'updatedFields' => [
                'createdAt',
                'id',
                'price',
                'productId',
                'productVersionId',
                'quantityStart',
                'ruleId',
                'versionId',
            ],
            'versionId' => Defaults::LIVE_VERSION,
        ]], $payload);
    }

    public function testCreatesHookableEntityInsertWithoutVersionId(): void
    {
        $id = Uuid::randomHex();

        /** @var EntityRepository<SalesChannelDomainCollection> */
        $salesChannelDomainRepository = static::getContainer()->get('sales_channel_domain.repository');
        $writtenEvent = $this->insertSalesChannelDomain($id, $salesChannelDomainRepository);

        $hookables = $this->hookableEventFactory->createHookablesFor($writtenEvent);

        static::assertCount(1, $hookables);
        $event = $hookables[0];
        static::assertSame('sales_channel_domain.written', $event->getName());

        $payload = $event->getWebhookPayload();
        static::assertCount(1, $payload);
        $actualUpdatedFields = $payload[0]['updatedFields'];
        unset($payload[0]['updatedFields']);

        static::assertSame([[
            'entity' => 'sales_channel_domain',
            'operation' => 'insert',
            'primaryKey' => $id,
        ]], $payload);

        $expectedUpdatedFields = [
            'id',
            'salesChannelId',
            'url',
            'languageId',
            'currencyId',
            'snippetSetId',
        ];

        foreach ($expectedUpdatedFields as $field) {
            static::assertContains($field, $actualUpdatedFields);
        }
    }

    /**
     * @param EntityRepository<ProductCollection> $productRepository
     */
    private function insertProduct(string $id, EntityRepository $productRepository): EntityWrittenContainerEvent
    {
        return $productRepository->upsert([
            [
                'id' => $id,
                'name' => 'testProduct',
                'productNumber' => 'SWC-1000',
                'stock' => 100,
                'manufacturer' => [
                    'name' => 'app creator',
                ],
                'price' => [
                    [
                        'gross' => 100,
                        'net' => 200,
                        'linked' => false,
                        'currencyId' => Defaults::CURRENCY,
                    ],
                ],
                'tax' => [
                    'name' => 'luxury',
                    'taxRate' => '25',
                ],
            ],
        ], Context::createDefaultContext());
    }

    /**
     * @param EntityRepository<SalesChannelDomainCollection> $salesChannelDomainRepository
     */
    private function insertSalesChannelDomain(
        string $id,
        EntityRepository $salesChannelDomainRepository
    ): EntityWrittenContainerEvent {
        return $salesChannelDomainRepository->upsert([
            [
                'id' => $id,
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
                'url' => 'http://test.com',
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
            ],
        ], Context::createDefaultContext());
    }
}
