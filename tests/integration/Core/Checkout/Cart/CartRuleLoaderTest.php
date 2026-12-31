<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Cart;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartPersister;
use Shopware\Core\Checkout\Cart\CartRuleLoader;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\Lifecycle\AppLifecycle;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\TaxFreeConfig;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\AppSystemTestBehaviour;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Integration\Builder\Customer\CustomerBuilder;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('checkout')]
class CartRuleLoaderTest extends TestCase
{
    use AppSystemTestBehaviour;
    use IntegrationTestBehaviour;

    #[DataProvider('taxConfigProvider')]
    public function testTaxFreeConfig(string $accountType, bool $taxCustomerConfig, bool $taxBusinessConfig, string $expectedTaxConfig): void
    {
        $cartRuleLoader = static::getContainer()->get(CartRuleLoader::class);

        $customerGroup = new CustomerGroupEntity();
        $customerGroup->setId(Uuid::randomHex());
        $customerGroup->setDisplayGross(true);

        $customer = new CustomerEntity();
        $customer->setAccountType($accountType);
        $customer->setId(Uuid::randomHex());
        $customer->setGroup($customerGroup);
        $customer->setCompany('test-company');
        $customer->setVatIds(['DE123456789']);

        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $country->setActive(true);
        $country->setShippingAvailable(true);
        $country->setCheckVatIdPattern(false);
        $country->setIsEu(false);

        $currency = new CurrencyEntity();
        $currency->setId(Uuid::randomHex());
        $currency->setTaxFreeFrom(0.0);
        $currency->setFactor(1.5);

        $taxCustomerConfig = new TaxFreeConfig($taxCustomerConfig);
        $country->setCustomerTax($taxCustomerConfig);

        $taxBusinessConfig = new TaxFreeConfig($taxBusinessConfig);
        $country->setCompanyTax($taxBusinessConfig);

        $salesChannelContext = Generator::generateSalesChannelContext(currency: $currency, currentCustomerGroup: $customerGroup, customer: $customer, country: $country);

        $cart = new Cart('test');

        $result = $cartRuleLoader->loadByCart($salesChannelContext, $cart, new CartBehavior());
        static::assertSame($expectedTaxConfig, $result->getCart()->getPrice()->getTaxStatus());
    }

    public static function taxConfigProvider(): \Generator
    {
        yield 'customer account + customer tax free => tax-free' => [
            CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            true,
            false,
            CartPrice::TAX_STATE_FREE,
        ];

        yield 'business account + customer tax free => no tax-free' => [
            CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            true,
            false,
            CartPrice::TAX_STATE_GROSS,
        ];

        yield 'customer account + business tax free => no tax-free' => [
            CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            false,
            true,
            CartPrice::TAX_STATE_GROSS,
        ];

        yield 'business tax + business tax free => tax-free' => [
            CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            false,
            true,
            CartPrice::TAX_STATE_FREE,
        ];

        yield 'customer account + no free tax => no tax-free' => [
            CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            false,
            false,
            CartPrice::TAX_STATE_GROSS,
        ];

        yield 'business account + no free tax => no tax-free' => [
            CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            false,
            false,
            CartPrice::TAX_STATE_GROSS,
        ];

        yield 'customer account + both free tax => tax-free' => [
            CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            true,
            true,
            CartPrice::TAX_STATE_FREE,
        ];

        yield 'business account + both free tax => tax-free' => [
            CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            true,
            true,
            CartPrice::TAX_STATE_FREE,
        ];
    }

    /**
     * @param list<string> $vatIds
     */
    #[DataProvider('contextTaxStateProvider')]
    public function testContextTaxStateMatchesCartTaxState(
        string $accountType,
        bool $customerTaxFree,
        bool $companyTaxFree,
        array $vatIds,
        string $expectedTaxState,
    ): void {
        $countryId = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT LOWER(HEX(id)) FROM country WHERE iso = :iso', ['iso' => 'AT']);

        static::getContainer()->get('country.repository')->update([[
            'id' => $countryId,
            'customerTax' => ['enabled' => $customerTaxFree, 'currencyId' => Defaults::CURRENCY, 'amount' => 0],
            'companyTax' => ['enabled' => $companyTaxFree, 'currencyId' => Defaults::CURRENCY, 'amount' => 0],
        ]], Context::createDefaultContext());

        $customer = (new CustomerBuilder(new IdsCollection(), 'customer'))
            ->defaultBillingAddress('default-address', ['countryId' => $countryId])
            ->add('accountType', $accountType)
            ->add('company', 'Acme GmbH')
            ->add('vatIds', $vatIds);

        static::getContainer()->get('customer.repository')->create([$customer->build()], Context::createDefaultContext());

        $context = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [SalesChannelContextService::CUSTOMER_ID => $customer->id],
        );
        $contextTaxState = $context->getTaxState();

        $cart = static::getContainer()->get(CartRuleLoader::class)
            ->loadByCart($context, new Cart($context->getToken()), new CartBehavior())
            ->getCart();

        static::assertSame($expectedTaxState, $contextTaxState);
        static::assertSame($expectedTaxState, $cart->getPrice()->getTaxStatus());
    }

    public static function contextTaxStateProvider(): \Generator
    {
        yield 'business account without VAT ID in country with B2C tax-free is taxed in context and cart' => [
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'customerTaxFree' => true,
            'companyTaxFree' => false,
            'vatIds' => [],
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'private account with company and VAT ID in country with B2B tax-free is taxed in context and cart' => [
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'customerTaxFree' => false,
            'companyTaxFree' => true,
            'vatIds' => ['ATU12345678'],
            'expectedTaxState' => CartPrice::TAX_STATE_GROSS,
        ];

        yield 'business account with VAT ID in country with B2B tax-free is tax-free in context and cart' => [
            'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
            'customerTaxFree' => false,
            'companyTaxFree' => true,
            'vatIds' => ['ATU12345678'],
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];

        yield 'private account in country with B2C tax-free is tax-free in context and cart' => [
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            'customerTaxFree' => true,
            'companyTaxFree' => false,
            'vatIds' => [],
            'expectedTaxState' => CartPrice::TAX_STATE_FREE,
        ];
    }

    public function testExistingCartLoadDoesNotRecreateDeletedCart(): void
    {
        $cartRuleLoader = static::getContainer()->get(CartRuleLoader::class);
        $cartPersister = static::getContainer()->get(CartPersister::class);

        $cart = new Cart(Uuid::randomHex());
        $cart->add(
            (new LineItem('A', LineItem::CUSTOM_LINE_ITEM_TYPE))
                ->setPriceDefinition(new QuantityPriceDefinition(10.0, new TaxRuleCollection()))
                ->setLabel('test')
        );

        $context = $this->createSalesChannelContext($cart->getToken());

        $cartPersister->save($cart, $context);

        $loadedCart = $cartPersister->load($cart->getToken(), $context);
        $loadedCart->setErrorHash('outdated');

        $cartPersister->delete($loadedCart->getToken(), $context);

        $result = $cartRuleLoader->loadByCart($context, $loadedCart, new CartBehavior());

        static::assertTrue($result->getCart()->has('A'));

        $count = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM cart WHERE token = :token',
            ['token' => $loadedCart->getToken()]
        );

        static::assertSame('0', (string) $count);
    }

    public function testPersistedCartUsesProductPriceAgainAfterAppScriptIsRemoved(): void
    {
        $this->loadAppsFromDir(__DIR__ . '/fixtures/apps/absolute-price-change');
        $context = $this->createPersistedProductCart(100);

        static::assertSame(0.01, $this->loadPersistedUnitPrice($context));

        $this->uninstallApp('absolute-price-change');

        static::assertSame(100.0, $this->loadPersistedUnitPrice($context));
    }

    public function testRelativeAppPriceChangeIsAppliedOnceWhenPersistedCartIsReloaded(): void
    {
        $this->loadAppsFromDir(__DIR__ . '/fixtures/apps/relative-price-change');
        $context = $this->createPersistedProductCart(100);

        static::assertSame(90.0, $this->loadPersistedUnitPrice($context));
        static::assertSame(90.0, $this->loadPersistedUnitPrice($context));
    }

    private function createPersistedProductCart(float $productPrice): SalesChannelContext
    {
        $ids = new IdsCollection();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'product'))
                ->price($productPrice)
                ->visibility()
                ->build(),
        ], Context::createDefaultContext());

        $context = $this->createSalesChannelContext(Uuid::randomHex());

        $cart = new Cart($context->getToken());
        $cart->add(new LineItem('product', LineItem::PRODUCT_LINE_ITEM_TYPE, $ids->get('product')));

        $cart = static::getContainer()->get(CartRuleLoader::class)
            ->loadByCart($context, $cart, new CartBehavior(), true)
            ->getCart();

        static::getContainer()->get(CartPersister::class)->save($cart, $context);

        return $context;
    }

    /**
     * Loads the cart like a new request, the fetched product data is not part of the persisted cart
     */
    private function loadPersistedUnitPrice(SalesChannelContext $context): ?float
    {
        return static::getContainer()->get(CartRuleLoader::class)
            ->loadByToken($context, $context->getToken())
            ->getCart()
            ->get('product')
            ?->getPrice()
            ?->getUnitPrice();
    }

    private function uninstallApp(string $name): void
    {
        $id = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT LOWER(HEX(id)) FROM app WHERE name = :name', ['name' => $name]);
        static::assertIsString($id);

        static::getContainer()->get(AppLifecycle::class)
            ->uninstall($name, ['id' => $id], Context::createDefaultContext());
    }

    private function createSalesChannelContext(string $token): SalesChannelContext
    {
        return static::getContainer()
            ->get(SalesChannelContextFactory::class)
            ->create($token, TestDefaults::SALES_CHANNEL);
    }
}
