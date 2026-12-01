<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Cart\Tax;

use Shopware\Core\Checkout\Cart\Extension\ResolveDispatchCountryExtension;
use Shopware\Core\Checkout\Cart\Extension\ResolveVatIdsExtension;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Validation\VatIdPatternProvider;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Decides the intra-EU B2B exemption and the tax country by the seller's member state. The seller's
 * country is set in Settings > Basic information and falls back to the sales channel's default country.
 *
 * @final
 */
#[Package('checkout')]
class IntraCommunityTaxResolver implements ResetInterface
{
    /**
     * @internal
     *
     * Line items that are shipped unless their product type is digital.
     */
    public const GOODS_LINE_ITEM_TYPES = [LineItem::PRODUCT_LINE_ITEM_TYPE, LineItem::CUSTOM_LINE_ITEM_TYPE];

    /**
     * @internal
     */
    public const SELLER_COUNTRY_CONFIG_KEY = 'core.basicInformation.sellerCountryId';

    /**
     * @var array<string, string> sales channel id => id of its default country
     */
    private array $salesChannelCountryIds = [];

    /**
     * @var array<string, bool> order id and version id => whether all products and custom line items of the order are digital
     */
    private array $digitalOnlyOrders = [];

    /**
     * @var \WeakMap<CustomerEntity|OrderEntity, \WeakMap<CountryEntity, array<string, mixed>>> what the extensions resolved for a customer or an order and a tax country
     */
    private \WeakMap $resolved;

    /**
     * @internal
     *
     * @param EntityRepository<CountryCollection> $countryRepository
     * @param EntityRepository<OrderLineItemCollection> $orderLineItemRepository
     */
    public function __construct(
        private readonly VatIdPatternProvider $vatIdPatternProvider,
        private readonly SystemConfigService $systemConfigService,
        private readonly EntityRepository $countryRepository,
        private readonly ExtensionDispatcher $extensions,
        private readonly EntityRepository $orderLineItemRepository,
    ) {
        $this->resolved = new \WeakMap();
    }

    /**
     * CartRuleLoader applies the cart amount and currency thresholds.
     */
    public function isExempt(?CustomerEntity $customer, CountryEntity $deliveryCountry, string $salesChannelId): bool
    {
        if (!$this->isCompanyTaxFree($customer, $deliveryCountry)) {
            return false;
        }

        if (!$deliveryCountry->getIsEu()) {
            return true;
        }

        $vatIds = $this->resolveVatIds($salesChannelId, $deliveryCountry, $customer, null);
        $dispatchCountryId = $this->resolveDispatchCountryId($salesChannelId, $deliveryCountry, $customer, null);

        return $this->isIntraCommunity($vatIds, $deliveryCountry, $this->vatIdPatternProvider->getMemberStateOfCountry($dispatchCountryId));
    }

    public function getTaxCountryId(?CustomerEntity $customer, CountryEntity $deliveryCountry, string $salesChannelId): string
    {
        // Keep VAT-based country selection opt-in through the destination's B2B setting.
        if (!$this->isCompanyTaxFree($customer, $deliveryCountry) || !$deliveryCountry->getIsEu()) {
            return $deliveryCountry->getId();
        }

        $vatIds = $this->resolveVatIds($salesChannelId, $deliveryCountry, $customer, null);
        if ($vatIds === []) {
            return $deliveryCountry->getId();
        }

        $dispatchCountryId = $this->resolveDispatchCountryId($salesChannelId, $deliveryCountry, $customer, null);
        $dispatchState = $this->vatIdPatternProvider->getMemberStateOfCountry($dispatchCountryId);

        return $this->hasVatIdOfState($vatIds, $dispatchState) ? $dispatchCountryId : $deliveryCountry->getId();
    }

    /**
     * @internal
     *
     * A cart with only digital products has nothing to ship, so it is taxed by the billing country.
     * This applies to business customers when the seller is in the EU. Documents pass the order.
     */
    public function isTaxedByBillingCountry(?CustomerEntity $customer, CountryEntity $billingCountry, string $salesChannelId, ?OrderEntity $order = null): bool
    {
        if ($customer?->getAccountType() !== CustomerEntity::ACCOUNT_TYPE_BUSINESS) {
            return false;
        }

        $dispatchCountryId = $this->resolveDispatchCountryId($salesChannelId, $billingCountry, $customer, $order);

        return $this->vatIdPatternProvider->getMemberStateOfCountry($dispatchCountryId) !== null;
    }

    /**
     * Orders the cart decided by the billing address are no intra-community delivery, their documents state reverse charge.
     */
    public function isIntraCommunityDelivery(OrderEntity $order): bool
    {
        return $this->getIntraCommunityDelivery($order) !== null;
    }

    /**
     * @internal
     */
    public function getIntraCommunityDelivery(OrderEntity $order): ?IntraCommunityDelivery
    {
        $shippingAddress = $this->getShippingAddress($order);
        $country = $shippingAddress?->getCountry();
        $vatIds = $this->getExemptVatIds($order, $country, isDecidedByBillingAddress: false);
        if ($shippingAddress === null || $vatIds === null) {
            return null;
        }

        return new IntraCommunityDelivery($shippingAddress, $this->getMemberStateVatId($vatIds));
    }

    /**
     * Whether the documents of a tax-free order the cart decided by the billing address state reverse charge: the rules
     * of an intra-community delivery, applied to the billing address.
     */
    public function isReverseCharge(OrderEntity $order): bool
    {
        return $this->getReverseChargeVatIds($order) !== null;
    }

    /**
     * @internal
     *
     * The buyer VAT ID an e-invoice states for reverse charge.
     */
    public function getReverseChargeVatId(OrderEntity $order): ?string
    {
        $vatIds = $this->getReverseChargeVatIds($order);

        return $vatIds === null ? null : $this->getMemberStateVatId($vatIds);
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $documentConfig
     *
     * @return array{intraCommunityDelivery: bool, reverseCharge: bool}
     */
    public function getDocumentNotes(OrderEntity $order, array $documentConfig): array
    {
        $displayNote = (bool) ($documentConfig['displayAdditionalNoteDelivery'] ?? false);

        return [
            'intraCommunityDelivery' => $displayNote && $this->isIntraCommunityDelivery($order),
            'reverseCharge' => $displayNote && $this->isReverseCharge($order),
        ];
    }

    public function reset(): void
    {
        $this->salesChannelCountryIds = [];
        $this->digitalOnlyOrders = [];
        $this->resolved = new \WeakMap();
    }

    private function getShippingAddress(OrderEntity $order): ?OrderAddressEntity
    {
        // The ZUGFeRD credit note drops the deliveries of the order it bills, but keeps the primary one
        $delivery = Feature::isActive('v6.8.0.0')
            ? $order->getPrimaryOrderDelivery()
            : $order->getDeliveries()?->first() ?? $order->getPrimaryOrderDelivery();

        return $delivery?->getShippingOrderAddress();
    }

    /**
     * @return list<string>|null
     */
    private function getReverseChargeVatIds(OrderEntity $order): ?array
    {
        return $this->getExemptVatIds($order, $this->getBillingAddress($order)?->getCountry(), isDecidedByBillingAddress: true);
    }

    /**
     * Documents state at most one of the two exemptions, the one of the address that decided the cart.
     *
     * @return list<string>|null the VAT IDs that count for the order, null if it is not exempt
     */
    private function getExemptVatIds(OrderEntity $order, ?CountryEntity $country, bool $isDecidedByBillingAddress): ?array
    {
        $customer = $order->getOrderCustomer()?->getCustomer();
        if ($customer?->getAccountType() !== CustomerEntity::ACCOUNT_TYPE_BUSINESS
            || $country === null
            || !$country->getIsEu()
            || $order->getPrice()->getTaxStatus() !== CartPrice::TAX_STATE_FREE
            || $this->isDecidedByBillingAddress($order, $customer) !== $isDecidedByBillingAddress
        ) {
            return null;
        }

        $vatIds = $this->resolveVatIds($order->getSalesChannelId(), $country, $customer, $order);
        $dispatchCountryId = $this->resolveDispatchCountryId($order->getSalesChannelId(), $country, $customer, $order);

        return $this->isIntraCommunity($vatIds, $country, $this->vatIdPatternProvider->getMemberStateOfCountry($dispatchCountryId)) ? $vatIds : null;
    }

    /**
     * Same switch as the cart's: an order of a business customer whose goods are all digital, sold by a seller in the EU.
     */
    private function isDecidedByBillingAddress(OrderEntity $order, ?CustomerEntity $customer): bool
    {
        $billingCountry = $this->getBillingAddress($order)?->getCountry();

        return $billingCountry !== null
            && $this->isDigitalOnly($order)
            && $this->isTaxedByBillingCountry($customer, $billingCountry, $order->getSalesChannelId(), $order);
    }

    /**
     * Same rule as the cart's: at least one product, and every product and custom line item, nested ones included, is digital.
     * They are read from the saved order, because credit notes narrow the loaded order to the credited items.
     */
    private function isDigitalOnly(OrderEntity $order): bool
    {
        $versionId = $order->getVersionId() ?? Defaults::LIVE_VERSION;
        $key = $order->getId() . '-' . $versionId;
        if (\array_key_exists($key, $this->digitalOnlyOrders)) {
            return $this->digitalOnlyOrders[$key];
        }

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('orderId', $order->getId()))
            ->addFilter(new EqualsAnyFilter('type', self::GOODS_LINE_ITEM_TYPES));
        $criteria->setTitle('intra-eu-tax-resolver::order-goods');

        $goods = $this->orderLineItemRepository
            ->search($criteria, Context::createDefaultContext()->createWithVersionId($versionId))
            ->getEntities()
            ->getElements();

        return $this->digitalOnlyOrders[$key] = array_any(
            $goods,
            static fn (OrderLineItemEntity $item): bool => $item->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE
        ) && array_all(
            $goods,
            static fn (OrderLineItemEntity $item): bool => $item->getPayloadValue(LineItem::PAYLOAD_PRODUCT_TYPE) === ProductDefinition::TYPE_DIGITAL
        );
    }

    private function getBillingAddress(OrderEntity $order): ?OrderAddressEntity
    {
        return $order->getBillingAddress() ?? $order->getAddresses()?->get($order->getBillingAddressId());
    }

    /**
     * The first VAT ID that starts with the code of a member state, in capitals, because EN 16931 rejects a buyer
     * VAT ID without it.
     *
     * @param list<string> $vatIds
     */
    private function getMemberStateVatId(array $vatIds): ?string
    {
        foreach ($vatIds as $vatId) {
            if ($this->vatIdPatternProvider->hasMemberStatePrefix($vatId)) {
                return strtoupper($vatId);
            }
        }

        return null;
    }

    /**
     * The delivery leaves the member state it is dispatched, and every VAT ID is one of the delivery country accepts.
     *
     * @param list<string> $vatIds
     * @param string|null $dispatchState null if the goods are dispatched from outside the EU or from an unknown country
     */
    private function isIntraCommunity(array $vatIds, CountryEntity $deliveryCountry, ?string $dispatchState): bool
    {
        if ($vatIds === []) {
            return false;
        }

        if (($dispatchState !== null && $deliveryCountry->getIso() === $dispatchState) || $this->hasVatIdOfState($vatIds, $dispatchState)) {
            return false;
        }

        $pattern = (string) $deliveryCountry->getVatIdPattern();
        if ($pattern === '' || !$deliveryCountry->getCheckVatIdPattern()) {
            return true;
        }

        foreach ($vatIds as $vatId) {
            // Without a dispatch state, a VAT ID of another member state cannot be told apart from a domestic one
            if (!$this->vatIdPatternProvider->matches($pattern, $vatId)
                && ($dispatchState === null || $this->vatIdPatternProvider->getMemberState($vatId) === null)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $vatIds
     */
    private function hasVatIdOfState(array $vatIds, ?string $memberState): bool
    {
        if ($memberState === null) {
            return false;
        }

        foreach ($vatIds as $vatId) {
            if ($this->vatIdPatternProvider->getMemberState($vatId) === $memberState) {
                return true;
            }
        }

        return false;
    }

    private function isCompanyTaxFree(?CustomerEntity $customer, CountryEntity $deliveryCountry): bool
    {
        return $customer?->getAccountType() === CustomerEntity::ACCOUNT_TYPE_BUSINESS && $deliveryCountry->getCompanyTax()->getEnabled();
    }

    /**
     * @return list<string>
     */
    private function resolveVatIds(string $salesChannelId, CountryEntity $taxCountry, ?CustomerEntity $customer, ?OrderEntity $order): array
    {
        return $this->resolveOnce(ResolveVatIdsExtension::NAME, $salesChannelId, $taxCountry, $customer, $order, fn (): array => $this->extensions->publish(
            name: ResolveVatIdsExtension::NAME,
            extension: new ResolveVatIdsExtension($salesChannelId, $taxCountry, $customer, $order),
            function: fn (string $salesChannelId, CountryEntity $taxCountry, ?CustomerEntity $customer, ?OrderEntity $order): array => $this->getVatIds($customer, $order),
        ));
    }

    /**
     * The public methods ask for the same customer or order several times per request and per document, the extensions
     * answer once. The VAT IDs and the seller's country are part of the key, so a changed customer or setting is resolved again.
     *
     * @template TResult
     *
     * @param \Closure(): TResult $resolve
     *
     * @return TResult
     */
    private function resolveOnce(string $name, string $salesChannelId, CountryEntity $taxCountry, ?CustomerEntity $customer, ?OrderEntity $order, \Closure $resolve): mixed
    {
        $subject = $order ?? $customer;
        if ($subject === null) {
            return $resolve();
        }

        $key = implode('|', [$name, $salesChannelId, $this->getSellerCountryId($salesChannelId), ...$this->getVatIds($customer, $order)]);
        /** @var \WeakMap<CountryEntity, array<string, mixed>> $countries */
        $countries = $this->resolved[$subject] ?? new \WeakMap();
        $this->resolved[$subject] = $countries;
        $resolved = $countries[$taxCountry] ?? [];
        if (!\array_key_exists($key, $resolved)) {
            $resolved[$key] = $resolve();
            $countries[$taxCountry] = $resolved;
        }

        return $resolved[$key];
    }

    /**
     * Documents read the VAT IDs saved on the order instead of the customer's current ones.
     *
     * @return list<string>
     */
    private function getVatIds(?CustomerEntity $customer, ?OrderEntity $order): array
    {
        $vatIds = $order !== null ? $order->getOrderCustomer()?->getVatIds() : $customer?->getVatIds();

        return array_values(array_filter($vatIds ?? []));
    }

    private function resolveDispatchCountryId(string $salesChannelId, CountryEntity $taxCountry, ?CustomerEntity $customer, ?OrderEntity $order): string
    {
        return $this->resolveOnce(ResolveDispatchCountryExtension::NAME, $salesChannelId, $taxCountry, $customer, $order, fn (): string => strtolower($this->extensions->publish(
            name: ResolveDispatchCountryExtension::NAME,
            extension: new ResolveDispatchCountryExtension($salesChannelId, $taxCountry, $customer, $order),
            function: fn (string $salesChannelId, CountryEntity $taxCountry, ?CustomerEntity $customer, ?OrderEntity $order): string => $this->getSellerCountryId($salesChannelId),
        )));
    }

    private function getSellerCountryId(string $salesChannelId): string
    {
        // Reading the config of an empty sales channel throws
        if ($salesChannelId === '') {
            return '';
        }

        $countryId = $this->systemConfigService->getString(self::SELLER_COUNTRY_CONFIG_KEY, $salesChannelId);

        return $countryId !== '' ? $countryId : $this->getSalesChannelCountryId($salesChannelId);
    }

    private function getSalesChannelCountryId(string $salesChannelId): string
    {
        if (\array_key_exists($salesChannelId, $this->salesChannelCountryIds)) {
            return $this->salesChannelCountryIds[$salesChannelId];
        }

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('salesChannelDefaultAssignments.id', $salesChannelId));
        $criteria->setTitle('intra-eu-tax-resolver::sales-channel-country');

        $countryId = $this->countryRepository->searchIds($criteria, Context::createDefaultContext())->firstId();

        return $this->salesChannelCountryIds[$salesChannelId] = (string) $countryId;
    }
}
