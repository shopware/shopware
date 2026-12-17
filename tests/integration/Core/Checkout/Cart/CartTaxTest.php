<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Cart;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Rule\AlwaysValidRule;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Validation\VatIdPatternProvider;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Util\FloatComparator;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Currency\CurrencyCollection;
use Shopware\Core\System\DeliveryTime\DeliveryTimeEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
#[Package('checkout')]
class CartTaxTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private KernelBrowser $browser;

    private IdsCollection $ids;

    private Connection $connection;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $productRepository;

    /**
     * @var EntityRepository<CustomerCollection>
     */
    private EntityRepository $customerRepository;

    /**
     * @var EntityRepository<CountryCollection>
     */
    private EntityRepository $countryRepository;

    /**
     * @var EntityRepository<CurrencyCollection>
     */
    private EntityRepository $currencyRepository;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        $this->connection = static::getContainer()->get(Connection::class);
        $this->productRepository = static::getContainer()->get('product.repository');
        $this->customerRepository = static::getContainer()->get('customer.repository');
        $this->countryRepository = static::getContainer()->get('country.repository');
        $this->currencyRepository = static::getContainer()->get('currency.repository');
    }

    /**
     * @param array<string> $vatIds
     */
    #[DataProvider('dataTestHandlingTaxFreeInStorefront')]
    public function testHandlingTaxFreeInStorefrontWithBaseCurrencyEuro(
        string $testCase,
        float $currencyTaxFreeFrom,
        bool $countryTaxFree,
        bool $countryCompanyTaxFree,
        float $countryTaxFreeFrom,
        float $countryCompanyTaxFreeFrom,
        int $quantity,
        ?array $vatIds = null,
        bool $checkVatIdPattern = true
    ): void {
        $this->createShippingMethod();

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel'),
            'shippingMethodId' => $this->ids->get('shipping'),
        ]);

        $this->browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', $this->ids->create('token'));

        $this->createProduct();

        $countryId = Uuid::fromBytesToHex($this->getCountryIdByIso());

        $this->createCustomerAndLogin($countryId);

        if ($vatIds) {
            $this->customerRepository->update(
                [['id' => $this->ids->get('customer'), 'vatIds' => $vatIds]],
                Context::createDefaultContext()
            );
        }

        $this->currencyRepository->update([[
            'id' => Defaults::CURRENCY,
            'taxFreeFrom' => $currencyTaxFreeFrom,
        ]], Context::createDefaultContext());

        $this->updateCountry(
            $countryId,
            $countryTaxFree,
            $countryTaxFreeFrom,
            $countryCompanyTaxFree,
            $countryCompanyTaxFreeFrom,
            Defaults::CURRENCY,
            $checkVatIdPattern
        );

        $this->browser->request(
            'POST',
            '/store-api/checkout/cart/line-item',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'items' => [
                    [
                        'id' => $this->ids->get('p1'),
                        'type' => 'product',
                        'referencedId' => $this->ids->get('p1'),
                        'quantity' => $quantity,
                    ],
                ],
            ])
        );

        static::assertSame(200, $this->browser->getResponse()->getStatusCode());

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        if ($testCase === 'tax-free') {
            static::assertSame((500 * $quantity) + 10, $response['price']['totalPrice']);
        } else {
            static::assertSame((550 * $quantity) + 11, $response['price']['totalPrice']);
        }
    }

    /**
     * @param array<string> $vatIds
     */
    #[DataProvider('dataTestHandlingTaxFreeInStorefront')]
    public function testHandlingTaxFreeInStorefrontWithBaseCurrencyCHF(
        string $testCase,
        float $currencyTaxFreeFrom,
        bool $countryTaxFree,
        bool $countryCompanyTaxFree,
        float $countryTaxFreeFrom,
        float $countryCompanyTaxFreeFrom,
        int $quantity,
        ?array $vatIds = null,
        bool $checkVatIdPattern = true
    ): void {
        $currencyId = Uuid::fromBytesToHex($this->getCurrencyIdByIso('CHF'));

        $this->createShippingMethod();
        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel'),
            'currencyId' => $currencyId,
            'shippingMethodId' => $this->ids->get('shipping'),
        ]);

        $this->browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', $this->ids->create('token'));

        $this->createProduct();

        $countryId = Uuid::fromBytesToHex($this->getCountryIdByIso('CH'));

        $this->createCustomerAndLogin($countryId);

        if ($vatIds) {
            $this->customerRepository->update(
                [['id' => $this->ids->get('customer'), 'vatIds' => $vatIds]],
                Context::createDefaultContext()
            );
        }

        $this->currencyRepository->update([[
            'id' => $currencyId,
            'taxFreeFrom' => $currencyTaxFreeFrom,
        ]], Context::createDefaultContext());

        $this->updateCountry(
            $countryId,
            $countryTaxFree,
            $countryTaxFreeFrom,
            $countryCompanyTaxFree,
            $countryCompanyTaxFreeFrom,
            Defaults::CURRENCY,
            $checkVatIdPattern
        );

        $this->browser->request(
            'POST',
            '/store-api/checkout/cart/line-item',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'items' => [
                    [
                        'id' => $this->ids->get('p1'),
                        'type' => 'product',
                        'referencedId' => $this->ids->get('p1'),
                        'quantity' => $quantity,
                    ],
                ],
            ])
        );

        static::assertSame(200, $this->browser->getResponse()->getStatusCode());

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        if ($testCase === 'tax-free') {
            static::assertSame((550 * $quantity) + 11, $response['price']['totalPrice']);
        } else {
            static::assertSame((605 * $quantity) + 12.1, $response['price']['totalPrice']);
        }
    }

    #[DataProvider('dataTestHandlingTaxFreeInStorefrontWithCountryBaseCurrencyUSD')]
    public function testHandlingTaxFreeInStorefrontWithCountryBaseCurrencyUSD(
        string $testCase,
        bool $countryTaxFree,
        bool $countryCompanyTaxFree,
        float $countryTaxFreeFrom,
        float $countryCompanyTaxFreeFrom,
        int $quantity
    ): void {
        $currencyId = Uuid::fromBytesToHex($this->getCurrencyIdByIso('USD'));

        $this->createShippingMethod();
        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel'),
            'currencyId' => $currencyId,
            'shippingMethodId' => $this->ids->get('shipping'),
        ]);

        $this->browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', $this->ids->create('token'));

        $this->createProduct();

        $usCountryId = Uuid::fromBytesToHex($this->getCountryIdByIso('US'));

        $this->createCustomerAndLogin($usCountryId);

        $this->updateCountry(
            $usCountryId,
            $countryTaxFree,
            $countryTaxFreeFrom,
            $countryCompanyTaxFree,
            $countryCompanyTaxFreeFrom,
            $currencyId
        );

        $this->browser->request(
            'POST',
            '/store-api/checkout/cart/line-item',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'items' => [
                    [
                        'id' => $this->ids->get('p1'),
                        'type' => 'product',
                        'referencedId' => $this->ids->get('p1'),
                        'quantity' => $quantity,
                    ],
                ],
            ])
        );

        static::assertSame(200, $this->browser->getResponse()->getStatusCode());

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        if ($testCase === 'tax-free') {
            static::assertSame(FloatComparator::cast((585.43 * $quantity) + 11.71), $response['price']['totalPrice']);
        } else {
            static::assertSame(FloatComparator::cast((643.97 * $quantity) + 12.88), $response['price']['totalPrice']);
        }
    }

    /**
     * string $testCase
     * bool $countryTaxFree
     * bool $countryCompanyTaxFree
     * float $countryTaxFreeFrom
     * float $countryCompanyTaxFreeFrom
     * int $quantity
     *
     * @return array<mixed>
     */
    public static function dataTestHandlingTaxFreeInStorefrontWithCountryBaseCurrencyUSD(): array
    {
        return [
            'case 1 tax-free' => ['tax-free', true, false, 100, 100, 1],
            'case 2 tax-free' => ['tax-free', true, false, 1000, 100, 2],
            'case 3 tax-free' => ['no tax-free', true, true, 1000, 100, 1],
            'case 4 tax-free' => ['tax-free', true, true, 1000, 1000, 2],
            'case 5 no-tax-free' => ['no-tax-free', true, false, 1000, 100, 1],
            'case 6 no-tax-free' => ['no-tax-free', true, true, 1000, 1000, 1],
            'case 7 no-tax-free' => ['no-tax-free', false, false, 1000, 1000, 1],
            'case 8 no-tax-free' => ['no-tax-free', false, false, 1000, 1000, 2],
            'case 9 tax-free' => ['no tax-free', false, true, 100, 100, 1],
            'case 10 tax-free' => ['no tax-free', false, true, 100, 1000, 2],
            'case 11 tax-free' => ['tax-free', true, true, 100, 1000, 1],
        ];
    }

    /**
     * string $testCase
     * float $currencyTaxFreeFrom
     * bool $countryTaxFree
     * bool $countryCompanyTaxFree
     * float $countryTaxFreeFrom
     * float $countryCompanyTaxFreeFrom
     * int $quantity
     * ?array vatIds
     * ?bool checkVatIdPattern
     *
     * @return array<array<mixed>>
     */
    public static function dataTestHandlingTaxFreeInStorefront(): array
    {
        return [
            'case 1 tax-free' => ['tax-free', 500, false, false, 0, 0, 1],
            'case 2 tax-free' => ['tax-free', 1000, false, false, 0, 0, 2],
            'case 3 no tax-free' => ['no tax-free', 1000, false, false, 0, 0, 1],
            'case 4 no tax-free' => ['no tax-free', 1000, true, false, 100, 0,  1],
            'case 5 no tax-free' => ['no tax-free', 1000, true, true, 100, 0, 1],
            'case 6 no tax-free' => ['no tax-free', 1000, false, true, 100, 0, 1],
            'case 7 no tax-free' => ['no tax-free', 1000, false, true, 100, 100, 1],
            'case 8 no tax-free' => ['no tax-free', 1000, true, false, 100, 100,  1],
            'case 9 no tax-free' => ['no tax-free', 1000, true, true, 100, 100, 1],
            'case 10 tax-free' => ['tax-free', 0, true, true, 100, 100, 1],
            'case 11 tax-free' => ['no tax-free', 0, false, true, 100, 100, 1],
            'case 12 tax-free' => ['no tax-free', 0, false, true, 0, 100, 1],
            'case 13 tax-free' => ['no tax-free', 0, false, true, 1000, 100, 1],
            'case 14 tax-free' => ['tax-free', 0, true, false, 100, 100, 1],
            'case 15 tax-free' => ['tax-free', 0, true, false, 100, 1000, 1],
            'case 16 tax-free' => ['tax-free', 0, true, false, 100, 0, 1],
            'case 17 tax-free' => ['tax-free', 0, true, false, 1000, 0, 2],
            'case 18 tax-free' => ['no tax-free', 0, false, true, 0, 1000, 2],
            'case 19 tax-free' => ['no tax-free', 0, false, true, 0, 999.99, 3],
            'case 20 tax-free' => ['tax-free', 0, true, false, 1000, 0, 3],
            'case 21 no tax-free' => ['no tax-free', 0, true, true, 1000, 100, 1, ['DE1234567890123'], true],
            'case 22 tax-free' => ['no tax-free', 0, false, true, 1000, 100, 1, ['DE1234567890123'], false],
            'case 23 tax-free' => ['no tax-free', 0, false, true, 1000, 100, 1, ['DE123456789'], false],
            'case 24 tax-free' => ['no tax-free', 0, false, true, 1000, 100, 1, ['DE123456789'], true],
        ];
    }

    public function testCompanyTaxFreeWithVatIdOfOtherEuMemberState(): void
    {
        $this->prepareIntraCommunityDelivery();
        $this->createCrossBorderCustomerAndLogin(CustomerEntity::ACCOUNT_TYPE_BUSINESS);

        // 500 net for the product + 10 net for the shipping
        static::assertSame(['tax-free', 510.0], $this->addProductAndReadCartPrice());
        static::assertSame(['tax-free', 510.0], $this->placeOrderAndReadPrice());
    }

    public function testPrivateAccountIsNotCompanyTaxFreeWithVatIdOfOtherEuMemberState(): void
    {
        $this->prepareIntraCommunityDelivery();

        // Same company and VAT ID as the B2B case; only the account type differs
        $this->createCrossBorderCustomerAndLogin(CustomerEntity::ACCOUNT_TYPE_PRIVATE);

        // 550 gross for the product + 11 gross for the shipping
        static::assertSame(['gross', 561.0], $this->addProductAndReadCartPrice());
        static::assertSame(['gross', 561.0], $this->placeOrderAndReadPrice());
    }

    private function createProduct(): void
    {
        $this->productRepository->create([
            [
                'id' => $this->ids->create('p1'),
                'productNumber' => $this->ids->get('p1'),
                'stock' => 10,
                'name' => 'Test',
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 550, 'net' => 500, 'linked' => false]],
                'manufacturer' => ['id' => $this->ids->create('manufacturerId'), 'name' => 'test'],
                'tax' => ['id' => $this->ids->create('tax'), 'taxRate' => 10, 'name' => 'standard'],
                'active' => true,
                'visibilities' => [
                    ['salesChannelId' => $this->ids->get('sales-channel'), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
                ],
            ],
        ], Context::createDefaultContext());
    }

    private function createCustomerAndLogin(string $countryId): void
    {
        $email = Uuid::randomHex() . '@example.com';
        $this->createCustomer($countryId, $email);

        $this->login($email, 'shopware');
    }

    private function login(?string $email = null, ?string $password = null): void
    {
        $this->browser
            ->request(
                'POST',
                '/store-api/account/login',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                (string) json_encode([
                    'email' => $email,
                    'password' => $password,
                ], \JSON_THROW_ON_ERROR)
            );

        $response = $this->browser->getResponse();

        // After login successfully, the context token will be set in the header
        $contextToken = $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN) ?? '';
        static::assertNotSame('', $contextToken);

        $this->browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', $contextToken);
    }

    private function createCustomer(string $countryId, string $email): void
    {
        $customer = [
            'id' => $this->ids->create('customer'),
            'salesChannelId' => $this->ids->get('sales-channel'),
            'defaultShippingAddress' => [
                'id' => $this->ids->create('address'),
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Musterstraße 1',
                'city' => 'Schöppingen',
                'zipcode' => '12345',
                'salutationId' => $this->getValidSalutationId(),
                'countryId' => $countryId,
            ],
            'defaultBillingAddressId' => $this->ids->get('address'),
            'groupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
            'email' => $email,
            'password' => TestDefaults::HASHED_PASSWORD,
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'salutationId' => $this->getValidSalutationId(),
            'customerNumber' => '12345',
            'vatIds' => ['DE123456789'],
            'company' => 'Test',
        ];

        $this->customerRepository->create([$customer], Context::createDefaultContext());
    }

    private function updateCountry(
        string $countryId,
        bool $countryTaxFree,
        float $countryTaxFreeFrom,
        bool $countryCompanyTaxFree,
        float $countryCompanyTaxFreeFrom,
        string $currencyId = Defaults::CURRENCY,
        bool $checkVatIdPattern = true
    ): void {
        $this->countryRepository->update([[
            'id' => $countryId,
            'customerTax' => [
                'enabled' => $countryTaxFree,
                'currencyId' => $currencyId,
                'amount' => $countryTaxFreeFrom,
            ],
            'companyTax' => [
                'enabled' => $countryCompanyTaxFree,
                'currencyId' => $currencyId,
                'amount' => $countryCompanyTaxFreeFrom,
            ],
            'vatIdPattern' => '(DE)?[0-9]{9}',
            'checkVatIdPattern' => $checkVatIdPattern,
        ]], Context::createDefaultContext());
    }

    private function getCountryIdByIso(string $iso = 'DE'): string
    {
        return $this->connection->fetchOne('SELECT id FROM country WHERE iso = :iso', ['iso' => $iso]);
    }

    private function getCurrencyIdByIso(string $iso = 'EUR'): string
    {
        return $this->connection->fetchOne('SELECT id FROM currency WHERE iso_code = :iso', ['iso' => $iso]);
    }

    private function createShippingMethod(bool $alwaysAvailable = false): void
    {
        $data = [
            [
                'id' => $this->ids->create('shipping'),
                'active' => true,
                'bindShippingfree' => false,
                'name' => 'test',
                'technicalName' => 'shipping_test',
                'availabilityRule' => [
                    'id' => $this->ids->create('rule'),
                    'name' => 'asd',
                    'priority' => 2,
                    'conditions' => $alwaysAvailable ? [['type' => AlwaysValidRule::RULE_NAME]] : [],
                ],
                'deliveryTime' => [
                    'id' => Uuid::randomHex(),
                    'name' => 'testDeliveryTime',
                    'min' => 1,
                    'max' => 90,
                    'unit' => DeliveryTimeEntity::DELIVERY_TIME_DAY,
                ],
                'prices' => [
                    [
                        'name' => 'Test',
                        'price' => 10,
                        'currencyId' => Defaults::CURRENCY,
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
                    ],
                ],
            ],
        ];

        static::getContainer()->get('shipping_method.repository')
            ->create($data, Context::createDefaultContext());
    }

    private function prepareIntraCommunityDelivery(): void
    {
        $this->createShippingMethod(alwaysAvailable: true);

        $this->ids->set('country-nl', Uuid::fromBytesToHex($this->getCountryIdByIso('NL')));
        $this->ids->set('country-be', Uuid::fromBytesToHex($this->getCountryIdByIso('BE')));

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel'),
            'shippingMethodId' => $this->ids->get('shipping'),
            'shippingMethods' => [['id' => $this->ids->get('shipping')]],
            'countries' => [
                ['id' => $this->getValidCountryId(null)],
                ['id' => $this->ids->get('country-nl')],
                ['id' => $this->ids->get('country-be')],
            ],
        ]);

        $this->browser->setServerParameter('HTTP_SW_CONTEXT_TOKEN', $this->ids->create('token'));

        $this->createProduct();

        $this->countryRepository->update([[
            'id' => $this->ids->get('country-be'),
            'customerTax' => [
                'enabled' => false,
                'currencyId' => Defaults::CURRENCY,
                'amount' => 0,
            ],
            'companyTax' => [
                'enabled' => true,
                'currencyId' => Defaults::CURRENCY,
                'amount' => 0,
            ],
            'checkVatIdPattern' => true,
        ]], Context::createDefaultContext());

        // A currency tax free amount of 0 disables the currency threshold, so the country one applies.
        $this->currencyRepository->update([[
            'id' => Defaults::CURRENCY,
            'taxFreeFrom' => 0,
        ]], Context::createDefaultContext());

        // The exemption is only granted against a member state the shop does not supply from itself
        static::getContainer()->get(SystemConfigService::class)->set(
            IntraCommunityTaxResolver::SELLER_COUNTRY_CONFIG_KEY,
            Uuid::fromBytesToHex($this->getCountryIdByIso('DE'))
        );

        static::getContainer()->get(VatIdPatternProvider::class)->reset();
        static::getContainer()->get(IntraCommunityTaxResolver::class)->reset();
    }

    private function createCrossBorderCustomerAndLogin(string $accountType): void
    {
        $email = Uuid::randomHex() . '@example.com';

        $this->customerRepository->create([[
            'id' => $this->ids->create('customer'),
            'salesChannelId' => $this->ids->get('sales-channel'),
            'accountType' => $accountType,
            'company' => 'Test',
            'vatIds' => ['NL123456789B01'],
            'defaultBillingAddress' => [
                'id' => $this->ids->create('billing-address'),
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Musterstraße 1',
                'city' => 'Amsterdam',
                'zipcode' => '1011',
                'salutationId' => $this->getValidSalutationId(),
                'countryId' => $this->ids->get('country-nl'),
            ],
            'defaultShippingAddress' => [
                'id' => $this->ids->create('shipping-address'),
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Musterstraße 1',
                'city' => 'Brussels',
                'zipcode' => '1000',
                'salutationId' => $this->getValidSalutationId(),
                'countryId' => $this->ids->get('country-be'),
            ],
            'groupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
            'email' => $email,
            'password' => TestDefaults::HASHED_PASSWORD,
            'firstName' => 'Max',
            'lastName' => 'Mustermann',
            'salutationId' => $this->getValidSalutationId(),
            'customerNumber' => '12345',
        ]], Context::createDefaultContext());

        $this->login($email, 'shopware');
    }

    /**
     * @return array{0: string, 1: float} the tax status and the total price of the cart
     */
    private function addProductAndReadCartPrice(): array
    {
        $this->browser->request(
            'POST',
            '/store-api/checkout/cart/line-item',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'items' => [
                    [
                        'id' => $this->ids->get('p1'),
                        'type' => 'product',
                        'referencedId' => $this->ids->get('p1'),
                        'quantity' => 1,
                    ],
                ],
            ], \JSON_THROW_ON_ERROR)
        );

        static::assertSame(200, $this->browser->getResponse()->getStatusCode());

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return [$response['price']['taxStatus'], (float) $response['price']['totalPrice']];
    }

    /**
     * @return array{0: string, 1: float} the tax status and the total price of the placed order
     */
    private function placeOrderAndReadPrice(): array
    {
        $this->browser->request('POST', '/store-api/checkout/order');

        static::assertSame(200, $this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent());

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('order', $response['apiAlias']);

        return [$response['price']['taxStatus'], (float) $response['price']['totalPrice']];
    }
}
