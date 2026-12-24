<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Shipping\Validator;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceCollection;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceDefinition;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodDefinition;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Checkout\Shipping\Validator\ShippingMethodValidator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Sync\SyncBehavior;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Api\Sync\SyncService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\DeliveryTime\DeliveryTimeEntity;
use Shopware\Core\Test\Assert\WriteViolations;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('checkout')]
class ShippingMethodValidatorTest extends TestCase
{
    use IntegrationTestBehaviour;

    private IdsCollection $ids;

    private Context $context;

    /**
     * @var EntityRepository<ShippingMethodCollection>
     */
    private EntityRepository $shippingMethodRepository;

    /**
     * @var EntityRepository<ShippingMethodPriceCollection>
     */
    private EntityRepository $shippingMethodPriceRepository;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->context = Context::createDefaultContext();
        $this->shippingMethodRepository = static::getContainer()->get('shipping_method.repository');
        $this->shippingMethodPriceRepository = static::getContainer()->get('shipping_method_price.repository');
    }

    public function testDeletingTheLastPriceOfAnActiveShippingMethodIsRejected(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn () => $this->deletePrices(['price']));

        static::assertSame([$this->ids->get('price')], $this->fetchPriceIds());
    }

    public function testDeletingOneOfTwoPricesIsAllowed(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price', 'price2']);

        WriteViolations::assertAccepted(fn () => $this->deletePrices(['price']));

        static::assertSame([$this->ids->get('price2')], $this->fetchPriceIds());
    }

    public function testDeletingEveryPriceAtOnceIsRejected(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price', 'price2']);

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn () => $this->deletePrices(['price', 'price2']));

        static::assertCount(2, $this->fetchPriceIds());
    }

    public function testDeletingTheLastPriceOfAnInactiveShippingMethodIsAllowed(): void
    {
        $this->createShippingMethod(active: false, priceKeys: ['price']);

        WriteViolations::assertAccepted(fn () => $this->deletePrices(['price']));

        static::assertSame([], $this->fetchPriceIds());
    }

    public function testDeletingTheShippingMethodItselfIsAllowed(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        WriteViolations::assertAccepted(fn (): EntityWrittenContainerEvent => $this->shippingMethodRepository->delete(
            [['id' => $this->ids->get('shipping')]],
            $this->context
        ));
        static::assertSame([], $this->fetchPriceIds());
    }

    // The documented migration path: removal and replacement reach the validator as one write
    public function testReplacingEveryPriceWithinOneSyncIsAllowed(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        $operations = [
            new SyncOperation(
                'delete-old-prices',
                ShippingMethodPriceDefinition::ENTITY_NAME,
                SyncOperation::ACTION_DELETE,
                [['id' => $this->ids->get('price')]]
            ),
            new SyncOperation(
                'write-new-prices',
                ShippingMethodPriceDefinition::ENTITY_NAME,
                SyncOperation::ACTION_UPSERT,
                [$this->pricePayload('replacement') + ['shippingMethodId' => $this->ids->get('shipping')]]
            ),
        ];

        WriteViolations::assertAccepted(fn () => static::getContainer()->get(SyncService::class)
            ->sync($operations, $this->context, new SyncBehavior()));
        static::assertSame([$this->ids->get('replacement')], $this->fetchPriceIds());
    }

    public function testReplacingEveryPriceWithANestedZeroCostCartValuePriceWithinOneSyncIsAllowed(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        $operations = [
            new SyncOperation(
                'delete-old-prices',
                ShippingMethodPriceDefinition::ENTITY_NAME,
                SyncOperation::ACTION_DELETE,
                [['id' => $this->ids->get('price')]]
            ),
            new SyncOperation(
                'write',
                ShippingMethodDefinition::ENTITY_NAME,
                SyncOperation::ACTION_UPSERT,
                [[
                    'id' => $this->ids->get('shipping'),
                    'prices' => [[
                        'id' => $this->ids->create('replacement'),
                        'calculation' => 2,
                        'quantityStart' => 0,
                        'currencyPrice' => [[
                            'currencyId' => Defaults::CURRENCY,
                            'net' => 0,
                            'gross' => 0,
                            'linked' => true,
                        ]],
                    ]],
                ]]
            ),
        ];

        WriteViolations::assertAccepted(fn () => static::getContainer()->get(SyncService::class)
            ->sync($operations, $this->context, new SyncBehavior()));
        static::assertSame([$this->ids->get('replacement')], $this->fetchPriceIds());

        $replacement = $this->shippingMethodPriceRepository
            ->search(new Criteria([$this->ids->get('replacement')]), $this->context)
            ->getEntities()
            ->first();
        static::assertNotNull($replacement);
        static::assertSame(2, $replacement->getCalculation());
        static::assertSame(0.0, $replacement->getQuantityStart());

        $currencyPrices = $replacement->getCurrencyPrice();
        static::assertNotNull($currencyPrices);
        $price = $currencyPrices->getCurrencyPrice(Defaults::CURRENCY);
        static::assertNotNull($price);
        static::assertSame(0.0, $price->getNet());
        static::assertSame(0.0, $price->getGross());
    }

    public function testPriceInsertedAndDeletedWithinOneSyncDoesNotOffsetTheLastPriceDeletion(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        $operations = [
            new SyncOperation(
                'write-temporary-price',
                ShippingMethodPriceDefinition::ENTITY_NAME,
                SyncOperation::ACTION_UPSERT,
                [$this->pricePayload('temporary') + ['shippingMethodId' => $this->ids->get('shipping')]]
            ),
            new SyncOperation(
                'delete-all-prices',
                ShippingMethodPriceDefinition::ENTITY_NAME,
                SyncOperation::ACTION_DELETE,
                [
                    ['id' => $this->ids->get('price')],
                    ['id' => $this->ids->get('temporary')],
                ]
            ),
        ];

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn () => static::getContainer()->get(SyncService::class)
            ->sync($operations, $this->context, new SyncBehavior()));
        static::assertSame([$this->ids->get('price')], $this->fetchPriceIds());
    }

    public function testDeletingAndUpsertingTheSamePriceWithinOneSyncKeepsThePrice(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        $operations = [
            new SyncOperation(
                'delete-price',
                ShippingMethodPriceDefinition::ENTITY_NAME,
                SyncOperation::ACTION_DELETE,
                [['id' => $this->ids->get('price')]]
            ),
            new SyncOperation(
                'upsert-deleted-price',
                ShippingMethodPriceDefinition::ENTITY_NAME,
                SyncOperation::ACTION_UPSERT,
                [$this->pricePayload('price') + ['shippingMethodId' => $this->ids->get('shipping')]]
            ),
        ];

        WriteViolations::assertAccepted(fn () => static::getContainer()->get(SyncService::class)
            ->sync($operations, $this->context, new SyncBehavior()));
        static::assertSame([$this->ids->get('price')], $this->fetchPriceIds());
    }

    public function testReplacingTheLastPriceInTwoSeparateWritesIsAllowed(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        WriteViolations::assertAccepted(fn (): EntityWrittenContainerEvent => $this->shippingMethodPriceRepository->upsert(
            [$this->pricePayload('replacement') + ['shippingMethodId' => $this->ids->get('shipping')]],
            $this->context
        ));

        WriteViolations::assertAccepted(fn () => $this->deletePrices(['price']));
        static::assertSame([$this->ids->get('replacement')], $this->fetchPriceIds());
    }

    public function testRemovingEveryPriceWithinOneSyncIsRejected(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        $operations = [
            new SyncOperation(
                'rename',
                ShippingMethodDefinition::ENTITY_NAME,
                SyncOperation::ACTION_UPSERT,
                [['id' => $this->ids->get('shipping'), 'name' => 'renamed']]
            ),
            new SyncOperation(
                'delete-old-prices',
                ShippingMethodPriceDefinition::ENTITY_NAME,
                SyncOperation::ACTION_DELETE,
                [['id' => $this->ids->get('price')]]
            ),
        ];

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn () => static::getContainer()->get(SyncService::class)
            ->sync($operations, $this->context, new SyncBehavior()));
        static::assertSame([$this->ids->get('price')], $this->fetchPriceIds());
    }

    public function testMovingTheLastPriceAwayFromAnActiveShippingMethodIsRejected(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);
        $this->createShippingMethod(active: true, priceKeys: [], key: 'target');

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn (): EntityWrittenContainerEvent => $this->shippingMethodPriceRepository->update([[
            'id' => $this->ids->get('price'),
            'shippingMethodId' => $this->ids->get('target'),
        ]], $this->context));
        static::assertSame([$this->ids->get('price')], $this->fetchPriceIds());
        static::assertSame([], $this->fetchPriceIds('target'));
    }

    public function testActivatingAShippingMethodWithoutPricesIsRejected(): void
    {
        $this->createShippingMethod(active: false, priceKeys: []);

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn (): EntityWrittenContainerEvent => $this->shippingMethodRepository->update([[
            'id' => $this->ids->get('shipping'),
            'active' => true,
        ]], $this->context));
    }

    public function testActivatingAShippingMethodTogetherWithItsFirstPriceIsAllowed(): void
    {
        $this->createShippingMethod(active: false, priceKeys: []);

        WriteViolations::assertAccepted(fn (): EntityWrittenContainerEvent => $this->shippingMethodRepository->update([[
            'id' => $this->ids->get('shipping'),
            'active' => true,
            'prices' => [$this->pricePayload('price')],
        ]], $this->context));
    }

    public function testDeactivatingAShippingMethodWithoutPricesIsAllowed(): void
    {
        $this->createShippingMethod(active: false, priceKeys: []);

        WriteViolations::assertAccepted(fn (): EntityWrittenContainerEvent => $this->shippingMethodRepository->update([[
            'id' => $this->ids->get('shipping'),
            'active' => false,
        ]], $this->context));
    }

    // Two-step creation is an established flow; the route keeps such a method out of the storefront
    public function testCreatingAnActiveShippingMethodWithoutPricesIsStillAllowed(): void
    {
        WriteViolations::assertAccepted(fn () => $this->createShippingMethod(active: true, priceKeys: []));
    }

    public function testDeletingTheLastResolvingPriceIsRejectedWhileAPriceWithoutCurrencyValuesRemains(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);
        $this->addPriceWithoutCurrencyValues('empty');

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn () => $this->deletePrices(['price']));
        static::assertCount(2, $this->fetchPriceIds());
    }

    public function testDeletingAPriceWithoutCurrencyValuesIsAllowedWhileAResolvingPriceRemains(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);
        $this->addPriceWithoutCurrencyValues('empty');

        WriteViolations::assertAccepted(fn () => $this->deletePrices(['empty']));

        static::assertSame([$this->ids->get('price')], $this->fetchPriceIds());
    }

    public function testClearingTheCurrencyValuesOfTheLastPriceIsRejected(): void
    {
        $this->createShippingMethod(active: true, priceKeys: ['price']);

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn (): EntityWrittenContainerEvent => $this->shippingMethodPriceRepository->update([[
            'id' => $this->ids->get('price'),
            'currencyPrice' => null,
        ]], $this->context));
    }

    public function testActivatingAShippingMethodWhoseOnlyPriceHasNoCurrencyValuesIsRejected(): void
    {
        $this->createShippingMethod(active: false, priceKeys: []);
        $this->addPriceWithoutCurrencyValues('empty');

        WriteViolations::assertRejectedAt(['/prices' => ShippingMethodValidator::VIOLATION_ACTIVE_WITHOUT_PRICE], fn (): EntityWrittenContainerEvent => $this->shippingMethodRepository->update([[
            'id' => $this->ids->get('shipping'),
            'active' => true,
        ]], $this->context));
    }

    public function testRemovingTheTaxIdOfAShippingMethodWithFixedTaxIsRejected(): void
    {
        $this->createShippingMethod(active: false, priceKeys: []);
        $this->shippingMethodRepository->update([[
            'id' => $this->ids->get('shipping'),
            'taxType' => ShippingMethodEntity::TAX_TYPE_FIXED,
            'taxId' => $this->getValidTaxId(),
        ]], $this->context);

        WriteViolations::assertRejectedAt(['/0/taxId' => ShippingMethodValidator::VIOLATION_TAX_ID_REQUIRED], fn (): EntityWrittenContainerEvent => $this->shippingMethodRepository->update([[
            'id' => $this->ids->get('shipping'),
            'taxId' => null,
        ]], $this->context));
    }

    private function addPriceWithoutCurrencyValues(string $key, string $shippingMethodKey = 'shipping'): void
    {
        $this->shippingMethodPriceRepository->create([[
            'id' => $this->ids->create($key),
            'shippingMethodId' => $this->ids->get($shippingMethodKey),
            'calculation' => 1,
            'quantityStart' => 2,
        ]], $this->context);
    }

    /**
     * @param list<string> $priceKeys
     */
    private function createShippingMethod(bool $active, array $priceKeys, string $key = 'shipping'): void
    {
        $this->shippingMethodRepository->create([[
            'id' => $this->ids->create($key),
            'active' => $active,
            'name' => 'issue-19001-' . $key,
            'technicalName' => 'shipping_issue_19001_' . $key,
            'deliveryTime' => [
                'id' => Uuid::randomHex(),
                'name' => 'testDeliveryTime',
                'min' => 1,
                'max' => 3,
                'unit' => DeliveryTimeEntity::DELIVERY_TIME_DAY,
            ],
            'prices' => array_map($this->pricePayload(...), $priceKeys),
        ]], $this->context);
    }

    /**
     * @return array<string, mixed>
     */
    private function pricePayload(string $key): array
    {
        return [
            'id' => $this->ids->create($key),
            'calculation' => 1,
            'quantityStart' => 1,
            'currencyPrice' => [
                [
                    'currencyId' => Defaults::CURRENCY,
                    'net' => 10,
                    'gross' => 11,
                    'linked' => false,
                ],
            ],
        ];
    }

    /**
     * @param list<string> $priceKeys
     */
    private function deletePrices(array $priceKeys): void
    {
        $this->shippingMethodPriceRepository->delete(
            array_map(fn (string $key): array => ['id' => $this->ids->get($key)], $priceKeys),
            $this->context
        );
    }

    /**
     * @return list<string>
     */
    private function fetchPriceIds(string $shippingMethodKey = 'shipping'): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('shippingMethodId', $this->ids->get($shippingMethodKey)));

        /** @var list<string> $ids */
        $ids = $this->shippingMethodPriceRepository->searchIds($criteria, $this->context)->getIds();
        sort($ids);

        return $ids;
    }
}
