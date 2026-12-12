<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Validation\VatIdPatternProvider;
use Shopware\Core\Checkout\Document\Renderer\AbstractDocumentRenderer;
use Shopware\Core\Checkout\Document\Renderer\CreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\StornoRenderer;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentConfigLoader;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerationRequest;
use Shopware\Core\Checkout\DocumentV2\Provider\InvoiceDataProvider;
use Shopware\Core\Checkout\DocumentV2\Struct\ProviderInput;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\CountryAddToSalesChannelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Checkout\DocumentV2\DocumentV2Trait;

/**
 * Regression coverage for a commercial customer established in the Netherlands, holding a Dutch VAT ID
 * and taking delivery in Belgium: the intra-community exemption holds and the invoice, the cancellation
 * invoice and the credit note all agree with the cart.
 *
 * @internal
 */
#[Package('after-sales')]
class IntraCommunityVatExemptionTest extends TestCase
{
    use CountryAddToSalesChannelTestBehaviour;
    use DocumentV2Trait;

    private const DUTCH_VAT_ID = 'NL123456789B01';

    private const SWISS_VAT_ID = 'CHE116281838';

    private const INTRA_COMMUNITY_NOTE = 'Intra-community delivery (EU)';

    private string $customerId;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();

        $netherlands = $this->configureMemberState('NL', 'NL\d{9}B\d{2}');
        $belgium = $this->configureMemberState('BE', 'BE\d{10}');
        $this->addCountriesToSalesChannel([$netherlands, $belgium]);

        // The exemption is only granted against a member state the shop does not supply from itself
        $this->sellFrom('DE');

        $belgianShippingAddressId = Uuid::randomHex();

        $this->customerId = $this->createCustomer(
            [
                'defaultShippingAddressId' => $belgianShippingAddressId,
                'accountType' => CustomerEntity::ACCOUNT_TYPE_BUSINESS,
                'company' => 'Cross Border Trading BV',
            ],
            [
                'id' => $belgianShippingAddressId,
                'countryId' => $belgium,
                'salutationId' => $this->getValidSalutationId(),
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'street' => 'Grote Markt 1',
                'zipcode' => '1000',
                'city' => 'Brussel',
            ]
        );

        $this->setVatIds([self::DUTCH_VAT_ID]);

        // The trait points the billing address at the default country, but the buyer is established
        // in the Netherlands
        $this->moveBillingAddressTo($this->customerId, $netherlands);

        $this->salesChannelContext = $this->createSalesChannelContext();
    }

    public function testACrossBorderB2bOrderIsTaxFreeAndEveryDocumentCarriesTheNote(): void
    {
        $cart = $this->generateDemoCartWithTaxes([19]);
        static::assertSame(CartPrice::TAX_STATE_FREE, $cart->getPrice()->getTaxStatus());
        $orderId = $this->persistCart($cart);
        static::assertSame(CartPrice::TAX_STATE_FREE, $this->getOrderTaxStatus($orderId));

        $invoice = $this->render(static::getContainer()->get(InvoiceRenderer::class), $orderId);
        static::assertStringContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);
        // The product row and the shipping costs row
        static::assertSame(2, substr_count($invoice, '<td class="align-right">0 %</td>'));

        $invoiceId = $this->seedReferenceInvoice($orderId);
        $this->addCreditItemToOrder($orderId);
        $this->assertNoteOnEveryDocument(true, $orderId, $invoiceId);
        static::assertTrue($this->getV2InvoiceNote($orderId));

        $this->setVatIds(['', self::DUTCH_VAT_ID]);
        $cart = $this->createCart(1);
        static::assertSame(CartPrice::TAX_STATE_FREE, $cart->getPrice()->getTaxStatus());
        $orderWithEmptyVatIdId = $this->persistCart($cart);
        static::assertStringContainsString(self::INTRA_COMMUNITY_NOTE, $this->render(static::getContainer()->get(InvoiceRenderer::class), $orderWithEmptyVatIdId));
        static::assertTrue($this->getV2InvoiceNote($orderWithEmptyVatIdId));

        $this->setVatIds(['DE123456789']);
        $invoice = $this->render(static::getContainer()->get(InvoiceRenderer::class), $orderId, config: ['displayCustomerVatId' => true]);
        static::assertStringContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);
        static::assertStringContainsString(
            self::DUTCH_VAT_ID,
            $invoice,
            'The invoice must print the VAT ID the exemption was granted on, which is the order\'s own.'
        );
        static::assertStringNotContainsString('DE123456789', $invoice);

        $this->changeCompanyTax(false);
        static::assertSame(CartPrice::TAX_STATE_FREE, $this->getOrderTaxStatus($orderId));
        static::assertTrue($this->getV2InvoiceNote($orderId));
        $this->assertNoteOnEveryDocument(true, $orderId, $invoiceId);
    }

    #[DataProvider('taxedOrderStates')]
    public function testATaxedOrderKeepsTheNoteOffEveryDocument(string $taxState): void
    {
        static::getContainer()->get('customer_group.repository')->update([[
            'id' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
            'displayGross' => $taxState === CartPrice::TAX_STATE_GROSS,
        ]], $this->context);

        $this->changeCompanyTax(false);
        $cart = $this->createCart(0);
        static::assertSame($taxState, $cart->getPrice()->getTaxStatus());
        static::assertGreaterThan(0.0, $cart->getPrice()->getCalculatedTaxes()->getAmount());
        $orderId = $this->persistCart($cart);
        $invoiceId = $this->seedReferenceInvoice($orderId);
        $this->addCreditItemToOrder($orderId);

        $this->changeCompanyTax(true);
        static::assertSame($taxState, $this->getOrderTaxStatus($orderId));
        static::assertFalse($this->getV2InvoiceNote($orderId));
        $this->assertNoteOnEveryDocument(false, $orderId, $invoiceId);

        $this->changeCompanyTax(true, 1000);
        $cart = $this->createCart(1);
        static::assertSame($taxState, $cart->getPrice()->getTaxStatus());
        static::assertGreaterThan(0.0, $cart->getPrice()->getCalculatedTaxes()->getAmount());
        static::assertLessThan(1000.0, $cart->getPrice()->getTotalPrice());
        $orderBelowMinimumId = $this->persistCart($cart);
        static::assertSame($taxState, $this->getOrderTaxStatus($orderBelowMinimumId));
        static::assertFalse($this->getV2InvoiceNote($orderBelowMinimumId));
        $invoiceId = $this->seedReferenceInvoice($orderBelowMinimumId, '1001');
        $this->addCreditItemToOrder($orderBelowMinimumId);
        $this->assertNoteOnEveryDocument(false, $orderBelowMinimumId, $invoiceId);
    }

    public static function taxedOrderStates(): iterable
    {
        yield 'net order' => [CartPrice::TAX_STATE_NET];
        yield 'gross order' => [CartPrice::TAX_STATE_GROSS];
    }

    public function testAnOrderTheShopMayNotExemptStaysTaxedWithoutTheNote(): void
    {
        $this->setVatIds([self::SWISS_VAT_ID]);
        $this->assertNoNoteOnTheInvoice($this->placeTaxedOrder(0), 'a VAT ID of no member state');

        $this->setVatIds([self::DUTCH_VAT_ID]);
        // Germany, the test sales channel's default country, does not stand in for the missing setting
        $this->sellFrom(null);
        $this->assertNoNoteOnTheInvoice($this->placeTaxedOrder(1), 'a shop without a seller country');

        // The buyer is identified in the Netherlands, so a Dutch shop supplies domestically, which
        // Article 138 does not exempt
        $this->sellFrom('NL');
        $this->assertNoNoteOnTheInvoice($this->placeTaxedOrder(2), 'a shop supplying from the buyer\'s member state');

        static::getContainer()->get('country.repository')->update([[
            'id' => $this->salesChannelContext->getShippingLocation()->getCountry()->getId(),
            'checkVatIdPattern' => false,
        ]], $this->context);
        $this->resetIntraCommunityDecision();
        $orderId = $this->placeTaxedOrder(3);
        $invoiceId = $this->seedReferenceInvoice($orderId);
        $this->addCreditItemToOrder($orderId);
        $this->assertNoteOnEveryDocument(false, $orderId, $invoiceId);

        $this->setVatIds(['BE0123456789']);
        $this->assertNoNoteOnTheInvoice($orderId, 'The note must follow the order VAT ID after the customer changes their VAT ID.');
    }

    private function assertNoteOnEveryDocument(bool $expected, string $orderId, string $invoiceId): void
    {
        $documents = [
            'invoice' => $this->render(static::getContainer()->get(InvoiceRenderer::class), $orderId),
            'cancellation invoice' => $this->render(static::getContainer()->get(StornoRenderer::class), $orderId, $invoiceId),
            'credit note' => $this->render(static::getContainer()->get(CreditNoteRenderer::class), $orderId, $invoiceId),
        ];

        foreach ($documents as $name => $document) {
            static::assertSame($expected, str_contains($document, self::INTRA_COMMUNITY_NOTE), $name);
        }
    }

    private function assertNoNoteOnTheInvoice(string $orderId, string $message): void
    {
        static::assertStringNotContainsString(
            self::INTRA_COMMUNITY_NOTE,
            $this->render(static::getContainer()->get(InvoiceRenderer::class), $orderId),
            $message
        );
    }

    private function placeTaxedOrder(int $product): string
    {
        $cart = $this->createCart($product);
        static::assertNotSame(CartPrice::TAX_STATE_FREE, $cart->getPrice()->getTaxStatus());

        return $this->persistCart($cart);
    }

    /**
     * @param int $product each cart of a test needs its own, because product numbers are unique
     */
    private function createCart(int $product): Cart
    {
        $this->salesChannelContext = $this->createSalesChannelContext();

        return $this->generateDemoCartWithTaxes([$product => 19]);
    }

    private function changeCompanyTax(bool $enabled, float $minimumAmount = 0): void
    {
        static::getContainer()->get('country.repository')->update([[
            'id' => $this->salesChannelContext->getShippingLocation()->getCountry()->getId(),
            'companyTax' => [
                'enabled' => $enabled,
                'amount' => $minimumAmount,
                'currencyId' => $this->context->getCurrencyId(),
            ],
        ]], $this->context);
        $this->resetIntraCommunityDecision();
    }

    private function getV2InvoiceNote(string $orderId): bool
    {
        $documentConfig = $this->getBaseConfig('invoice');
        static::assertNotNull($documentConfig);
        $config = $documentConfig->getConfig();
        static::assertNotNull($config);
        $this->upsertBaseConfig(array_replace($config, [
            'displayAdditionalNoteDelivery' => true,
            'companyName' => 'Cross Border Trading',
            'companyStreet' => 'Example Street 1',
            'companyZipcode' => '12345',
            'companyCity' => 'Berlin',
            'companyCountryId' => static::getContainer()->get(SystemConfigService::class)->getString(IntraCommunityTaxResolver::SELLER_COUNTRY_CONFIG_KEY, TestDefaults::SALES_CHANNEL),
        ]), 'invoice');
        static::getContainer()->get(DocumentConfigLoader::class)->reset();

        $provider = static::getContainer()->get(InvoiceDataProvider::class);
        $criteria = new Criteria([$orderId]);
        $provider->enrichOrderCriteria($criteria);
        $order = static::getContainer()->get('order.repository')->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(OrderEntity::class, $order);

        return $provider->provideRenderingData(new ProviderInput($order, new DocumentGenerationRequest(
            $orderId,
            DocumentType::INVOICE,
            [DocumentFormat::PDF],
            Uuid::randomHex(),
            documentDate: self::DOCUMENT_DATE,
        )), $this->context)->intraCommunityDelivery;
    }

    /**
     * @param list<string> $vatIds
     */
    private function setVatIds(array $vatIds): void
    {
        static::getContainer()->get('customer.repository')->update([[
            'id' => $this->customerId,
            'vatIds' => $vatIds,
        ]], $this->context);
    }

    private function createSalesChannelContext(): SalesChannelContext
    {
        return static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [SalesChannelContextService::CUSTOMER_ID => $this->customerId]
        );
    }

    /**
     * Turns a country into a member state that checks the VAT ID format and grants companies tax freedom.
     */
    private function configureMemberState(string $iso, string $vatIdPattern): string
    {
        /** @var EntityRepository<CountryCollection> $countryRepository */
        $countryRepository = static::getContainer()->get('country.repository');

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('iso', $iso));

        $countryId = $countryRepository->searchIds($criteria, Context::createDefaultContext())->firstId();
        static::assertIsString($countryId);

        $countryRepository->update([[
            'id' => $countryId,
            'active' => true,
            'isEu' => true,
            'checkVatIdPattern' => true,
            'vatIdPattern' => $vatIdPattern,
            'vatIdRequired' => false,
            'companyTax' => [
                'enabled' => true,
                'amount' => 0,
                'currencyId' => Context::createDefaultContext()->getCurrencyId(),
            ],
        ]], Context::createDefaultContext());

        return $countryId;
    }

    private function moveBillingAddressTo(string $customerId, string $countryId): void
    {
        /** @var EntityRepository<CustomerCollection> $customerRepository */
        $customerRepository = static::getContainer()->get('customer.repository');

        $customer = $customerRepository->search(new Criteria([$customerId]), $this->context)->getEntities()->first();
        static::assertNotNull($customer);

        static::getContainer()->get('customer_address.repository')->update([[
            'id' => $customer->getDefaultBillingAddressId(),
            'countryId' => $countryId,
        ]], $this->context);
    }

    private function getOrderTaxStatus(string $orderId): string
    {
        /** @var EntityRepository<OrderCollection> $orderRepository */
        $orderRepository = static::getContainer()->get('order.repository');

        $order = $orderRepository->search(new Criteria([$orderId]), $this->context)->getEntities()->first();
        static::assertNotNull($order);

        $taxStatus = $order->getTaxStatus();
        static::assertIsString($taxStatus);

        return $taxStatus;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function render(
        AbstractDocumentRenderer $renderer,
        string $orderId,
        ?string $invoiceId = null,
        array $config = []
    ): string {
        $operation = new DocumentGenerateOperation(
            $orderId,
            HtmlRenderer::FILE_EXTENSION,
            ['displayAdditionalNoteDelivery' => true, 'displayLineItems' => true, 'displayPrices' => true] + $config,
            $invoiceId
        );

        $rendered = $renderer->render([$orderId => $operation], $this->context, new DocumentRendererConfig());

        static::assertSame(
            [],
            array_map(static fn (\Throwable $error): string => $error->getMessage(), $rendered->getErrors())
        );

        $document = $rendered->getSuccess()[$orderId] ?? null;
        static::assertInstanceOf(RenderedDocument::class, $document);

        return $document->getContent();
    }

    /**
     * @param string|null $iso null for a shop that has not configured its member state yet
     */
    private function sellFrom(?string $iso): void
    {
        static::getContainer()->get(SystemConfigService::class)->set(
            IntraCommunityTaxResolver::SELLER_COUNTRY_CONFIG_KEY,
            $iso === null ? null : $this->getCountryIdByIsoCode($iso)
        );

        $this->resetIntraCommunityDecision();
    }

    private function resetIntraCommunityDecision(): void
    {
        static::getContainer()->get(VatIdPatternProvider::class)->reset();
        static::getContainer()->get(IntraCommunityTaxResolver::class)->reset();
    }
}
