<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Context;

use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\AbstractTaxDetector;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupCollection;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\ProspectiveAddress;
use Shopware\Core\Checkout\Customer\ProspectiveCustomer;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\Aggregate\CurrencyCountryRounding\CurrencyCountryRoundingCollection;
use Shopware\Core\System\SalesChannel\BaseSalesChannelContext;
use Shopware\Core\System\SalesChannel\Event\SalesChannelContextPermissionsChangedEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleCollection;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleEntity;
use Shopware\Core\System\Tax\TaxCollection;
use Shopware\Core\System\Tax\TaxRuleType\TaxRuleTypeFilterInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[Package('discovery')]
class SalesChannelContextFactory extends AbstractSalesChannelContextFactory
{
    /**
     * @internal
     *
     * @param EntityRepository<CustomerCollection> $customerRepository
     * @param EntityRepository<CustomerGroupCollection> $customerGroupRepository
     * @param EntityRepository<CustomerAddressCollection> $addressRepository
     * @param EntityRepository<PaymentMethodCollection> $paymentMethodRepository
     * @param iterable<TaxRuleTypeFilterInterface> $taxRuleTypeFilter
     * @param EntityRepository<CurrencyCountryRoundingCollection> $currencyCountryRepository
     * @param EntityRepository<CountryCollection> $countryRepository
     */
    public function __construct(
        private readonly EntityRepository $customerRepository,
        private readonly EntityRepository $customerGroupRepository,
        private readonly EntityRepository $addressRepository,
        private readonly EntityRepository $paymentMethodRepository,
        private readonly AbstractTaxDetector $taxDetector,
        private readonly iterable $taxRuleTypeFilter,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly EntityRepository $currencyCountryRepository,
        private readonly AbstractBaseSalesChannelContextFactory $baseSalesChannelContextFactory,
        private readonly IntraCommunityTaxResolver $intraCommunityTaxResolver,
        private readonly EntityRepository $countryRepository,
    ) {
    }

    public function getDecorated(): AbstractSalesChannelContextFactory
    {
        throw new DecorationPatternException(self::class);
    }

    public function create(string $token, string $salesChannelId, array $options = []): SalesChannelContext
    {
        // we split the context generation to allow caching of the base context
        $base = $this->baseSalesChannelContextFactory->create($salesChannelId, $options);

        $customer = null;
        $prospectiveCustomer = null;
        if (\is_string($options[SalesChannelContextService::CUSTOMER_ID] ?? null)) {
            // load logged in customer and set active addresses
            $customer = $this->loadCustomer($options, $base->getContext());
        }

        if ($customer !== null) {
            // prefer the billing address over the sales channel country so a missing shipping address does not change the tax country
            $locationAddress = $customer->getActiveShippingAddress() ?? $customer->getActiveBillingAddress();
            $shippingLocation = $locationAddress !== null
                ? ShippingLocation::createFromAddress($locationAddress)
                : $base->getShippingLocation();

            $criteria = new Criteria([$customer->getGroupId()]);
            $criteria->setTitle('context-factory::customer-group');
            $customerGroup = $this->customerGroupRepository->search($criteria, $base->getContext())->getEntities()->first() ?? $base->getCurrentCustomerGroup();
        } else {
            // e.g. the order of a deleted customer still uses its own address instead of the sales channel country
            $injectedAddress = $this->getInjectedAddress($options, SalesChannelContextService::SHIPPING_ADDRESS)
                ?? $this->getInjectedAddress($options, SalesChannelContextService::BILLING_ADDRESS);
            if ($injectedAddress === null) {
                $prospectiveCustomer = $this->createProspectiveCustomer($token, $options, $base);
                $injectedAddress = $prospectiveCustomer?->getRuleCustomer()->getActiveShippingAddress();
            }

            $shippingLocation = $injectedAddress !== null
                ? ShippingLocation::createFromAddress($injectedAddress)
                : $base->getShippingLocation();
            $customerGroup = $base->getCurrentCustomerGroup();
        }

        $taxLocation = $this->getTaxLocation($base, $customer, $shippingLocation);
        $taxRules = $this->getTaxRules($base, $customer, $taxLocation);

        // detect active payment method, first check if checkout defined other payment method, otherwise validate if customer logged in, at least use shop default
        $payment = $this->getPaymentMethod($options, $base, $customer);

        [$itemRounding, $totalRounding] = $this->getCashRounding($base, $shippingLocation);

        $context = new Context(
            $base->getContext()->getSource(),
            [],
            $base->getCurrencyId(),
            $base->getContext()->getLanguageIdChain(),
            $base->getContext()->getVersionId(),
            $base->getCurrency()->getFactor(),
            true,
            CartPrice::TAX_STATE_GROSS,
            $itemRounding
        );

        $salesChannel = $base->getSalesChannel();

        $domainId = \is_string($options[SalesChannelContextService::DOMAIN_ID] ?? null) ? $options[SalesChannelContextService::DOMAIN_ID] : null;

        $salesChannelContext = new SalesChannelContext(
            $context,
            $token,
            $domainId,
            $salesChannel,
            $base->getCurrency(),
            $customerGroup,
            $taxRules,
            $payment,
            $base->getShippingMethod(),
            $shippingLocation,
            $customer,
            $itemRounding,
            $totalRounding,
            $base->getLanguageInfo(),
        );

        $salesChannelContext->setMeasurementSystem($base->getMeasurementSystemInfo());
        $salesChannelContext->setProspectiveCustomer($prospectiveCustomer);
        $salesChannelContext->setBillingTaxRules($this->getBillingTaxRules($base, $customer, $shippingLocation));

        if (\is_array($options[SalesChannelContextService::PERMISSIONS] ?? null)) {
            $salesChannelContext->setPermissions($options[SalesChannelContextService::PERMISSIONS]);

            $event = new SalesChannelContextPermissionsChangedEvent($salesChannelContext, $options[SalesChannelContextService::PERMISSIONS]);
            $this->eventDispatcher->dispatch($event);

            $salesChannelContext->lockPermissions();
        }

        if (\is_string($options[SalesChannelContextService::IMITATING_USER_ID] ?? null)) {
            $salesChannelContext->setImitatingUserId($options[SalesChannelContextService::IMITATING_USER_ID]);
        }

        $salesChannelContext->setTaxState($this->taxDetector->getTaxState($salesChannelContext));

        return $salesChannelContext;
    }

    private function getTaxLocation(BaseSalesChannelContext $context, ?CustomerEntity $customer, ShippingLocation $shippingLocation): ShippingLocation
    {
        $taxCountryId = $this->intraCommunityTaxResolver->getTaxCountryId($customer, $shippingLocation->getCountry(), $context->getSalesChannelId());
        if ($taxCountryId === $shippingLocation->getCountry()->getId()) {
            return $shippingLocation;
        }

        $criteria = new Criteria([$taxCountryId]);
        $criteria->setTitle('context-factory::tax-country');
        $sellerCountry = $this->countryRepository->search($criteria, $context->getContext())->getEntities()->first();

        // Origin VAT must not change delivery or cash rounding
        return $sellerCountry === null ? $shippingLocation : ShippingLocation::createFromCountry($sellerCountry);
    }

    private function getBillingTaxRules(BaseSalesChannelContext $context, ?CustomerEntity $customer, ShippingLocation $shippingLocation): ?TaxCollection
    {
        $billingAddress = $customer?->getActiveBillingAddress();
        $billingCountry = $billingAddress?->getCountry();
        if ($billingAddress === null
            || $billingCountry === null
            || $billingAddress->getId() === $shippingLocation->getAddress()?->getId()
            || !$this->intraCommunityTaxResolver->isTaxedByBillingCountry($customer, $billingCountry, $context->getSalesChannelId())
        ) {
            return null;
        }

        return $this->getTaxRules($context, $customer, $this->getTaxLocation($context, $customer, ShippingLocation::createFromAddress($billingAddress)));
    }

    private function getTaxRules(BaseSalesChannelContext $context, ?CustomerEntity $customer, ShippingLocation $shippingLocation): TaxCollection
    {
        // the taxes of the base context are matched against the shipping and the billing address
        $taxes = [];

        foreach ($context->getTaxRules()->getElements() as $key => $tax) {
            $taxRules = $tax->getRules();
            if ($taxRules === null) {
                $taxes[$key] = clone $tax;

                continue;
            }

            $filteredRules = $taxRules->filter(function (TaxRuleEntity $taxRule) use ($customer, $shippingLocation): bool {
                foreach ($this->taxRuleTypeFilter as $ruleTypeFilter) {
                    if ($ruleTypeFilter->match($taxRule, $customer, $shippingLocation)) {
                        return true;
                    }
                }

                return false;
            });

            $matchingRules = new TaxRuleCollection();
            $taxRule = $filteredRules->highestTypePosition();

            if ($taxRule) {
                $filteredRules = $filteredRules->filterByTypePosition($taxRule->getType()->getPosition());
                $taxRule = $filteredRules->latestActivationDate();

                if ($taxRule) {
                    $matchingRules->add($taxRule);
                }
            }

            // Swap rules before cloning so Struct::__clone() only clones the matching rule instead of every rule on the tax.
            $tax->setRules($matchingRules);
            try {
                $taxes[$key] = clone $tax;
            } finally {
                $tax->setRules($taxRules);
            }
        }

        return new TaxCollection($taxes);
    }

    /**
     * @codeCoverageIgnore
     *
     * @see \Shopware\Tests\Integration\Core\System\SalesChannel\Context\SalesChannelContextTest
     *
     * @param array<string, mixed> $options
     */
    private function getPaymentMethod(array $options, BaseSalesChannelContext $context, ?CustomerEntity $customer): PaymentMethodEntity
    {
        if ($customer === null || isset($options[SalesChannelContextService::PAYMENT_METHOD_ID])) {
            return $context->getPaymentMethod();
        }

        $id = $customer->getLastPaymentMethodId();

        if ($id === null || $id === $context->getPaymentMethod()->getId()) {
            return $context->getPaymentMethod();
        }

        $criteria = new Criteria([$id]);
        $criteria->addAssociation('media');
        $criteria->addAssociation('appPaymentMethod');
        $criteria->setTitle('context-factory::payment-method');
        $criteria->addFilter(new EqualsFilter('active', 1));
        $criteria->addFilter(new EqualsFilter('salesChannels.id', $context->getSalesChannelId()));

        return $this->paymentMethodRepository->search($criteria, $context->getContext())->getEntities()->get($id) ?? $context->getPaymentMethod();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function loadCustomer(array $options, Context $context): ?CustomerEntity
    {
        $addressIds = [];
        $customerId = $options[SalesChannelContextService::CUSTOMER_ID];

        $criteria = new Criteria([$customerId]);
        $criteria->setTitle('context-factory::customer');
        $criteria->addAssociation('salutation');

        $source = $context->getSource();
        \assert($source instanceof SalesChannelApiSource);

        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
            new EqualsFilter('customer.boundSalesChannelId', null),
            new EqualsFilter('customer.boundSalesChannelId', $source->getSalesChannelId()),
        ]));

        $customer = $this->customerRepository->search($criteria, $context)->getEntities()->get($customerId);
        // active check here instead of DAL filter due to no DB index
        if (!$customer?->getActive()) {
            return null;
        }

        $activeBillingAddressId = $options[SalesChannelContextService::BILLING_ADDRESS_ID] ?? $customer->getDefaultBillingAddressId();
        $activeShippingAddressId = $options[SalesChannelContextService::SHIPPING_ADDRESS_ID] ?? $customer->getDefaultShippingAddressId();

        $addressIds[] = $activeBillingAddressId;
        $addressIds[] = $activeShippingAddressId;
        $addressIds[] = $customer->getDefaultBillingAddressId();
        $addressIds[] = $customer->getDefaultShippingAddressId();

        $criteria = new Criteria(\array_unique($addressIds));
        $criteria->setTitle('context-factory::addresses');
        $criteria->addAssociation('salutation');
        $criteria->addAssociation('country');
        $criteria->addAssociation('countryState');

        $addresses = $this->addressRepository->search($criteria, $context)->getEntities();

        // a default address id can point to a deleted row, and the setters are not nullable yet
        // an existing requested address wins over an injected one, e.g. the order's address during recalculation
        $activeBillingAddress = $addresses->get($options[SalesChannelContextService::BILLING_ADDRESS_ID] ?? '')
            ?? $this->getInjectedAddress($options, SalesChannelContextService::BILLING_ADDRESS)
            ?? $addresses->get($customer->getDefaultBillingAddressId());
        if ($activeBillingAddress !== null) {
            $customer->setActiveBillingAddress($activeBillingAddress);
        }

        $activeShippingAddress = $addresses->get($options[SalesChannelContextService::SHIPPING_ADDRESS_ID] ?? '')
            ?? $this->getInjectedAddress($options, SalesChannelContextService::SHIPPING_ADDRESS)
            ?? $addresses->get($customer->getDefaultShippingAddressId());
        if ($activeShippingAddress !== null) {
            $customer->setActiveShippingAddress($activeShippingAddress);
        }

        $defaultBillingAddress = $addresses->get($customer->getDefaultBillingAddressId());
        if ($defaultBillingAddress !== null) {
            $customer->setDefaultBillingAddress($defaultBillingAddress);
        }

        $defaultShippingAddress = $addresses->get($customer->getDefaultShippingAddressId());
        if ($defaultShippingAddress !== null) {
            $customer->setDefaultShippingAddress($defaultShippingAddress);
        }

        return $customer;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function getInjectedAddress(array $options, string $option): ?CustomerAddressEntity
    {
        $address = $options[$option] ?? null;

        return $address instanceof CustomerAddressEntity ? $address : null;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createProspectiveCustomer(string $token, array $options, BaseSalesChannelContext $base): ?ProspectiveCustomer
    {
        $payload = $options[SalesChannelContextService::PROSPECTIVE_CUSTOMER] ?? null;
        if (!\is_array($payload)) {
            return null;
        }

        $shipping = ProspectiveAddress::fromPayload($payload['shippingAddress'] ?? null);
        if ($shipping === null) {
            return null;
        }

        // the route that stores the address also stores its country as the context country, so a mismatch means the country was changed afterwards
        $location = $base->getShippingLocation();
        if ($shipping->countryId !== $location->getCountry()->getId() || $shipping->countryStateId !== $location->getState()?->getId()) {
            return null;
        }

        $billing = ProspectiveAddress::fromPayload($payload['billingAddress'] ?? null);

        $customer = new CustomerEntity();
        $customer->assign([
            // derived from the token, so that the serialized shipping location does not get new ids on every request
            'id' => Uuid::fromStringToHex($token . '-prospective-customer'),
            'groupId' => $base->getCurrentCustomerGroup()->getId(),
            'group' => $base->getCurrentCustomerGroup(),
            'salesChannelId' => $base->getSalesChannelId(),
            'languageId' => $base->getContext()->getLanguageId(),
            'customerNumber' => '',
            'firstName' => '',
            'lastName' => '',
            'email' => '',
            'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE,
            // the values of a guest who registers right now: inactive or known customers must not be matched
            'guest' => true,
            'active' => true,
            'doubleOptInRegistration' => false,
            'orderCount' => 0,
            'orderTotalAmount' => 0.0,
            'reviewCount' => 0,
            'autoIncrement' => 0,
        ]);

        $shippingAddress = $this->createProspectiveAddress($shipping, Uuid::fromStringToHex($customer->getId() . '-shipping-address'), $customer->getId(), $location->getCountry(), $location->getState());
        $billingAddress = $billing === null ? $shippingAddress : $this->createProspectiveBillingAddress($billing, $customer->getId(), $shippingAddress, $base->getContext());

        $customer->assign([
            'defaultShippingAddressId' => $shippingAddress->getId(),
            'defaultShippingAddress' => $shippingAddress,
            'activeShippingAddress' => $shippingAddress,
            'defaultBillingAddressId' => $billingAddress->getId(),
            'defaultBillingAddress' => $billingAddress,
            'activeBillingAddress' => $billingAddress,
        ]);

        return new ProspectiveCustomer($shipping, $billing, $customer);
    }

    private function createProspectiveBillingAddress(ProspectiveAddress $billing, string $customerId, CustomerAddressEntity $shippingAddress, Context $context): CustomerAddressEntity
    {
        $country = $shippingAddress->getCountry();
        $state = $billing->countryStateId === $shippingAddress->getCountryStateId() ? $shippingAddress->getCountryState() : null;

        if ($billing->countryId !== $shippingAddress->getCountryId() || ($state === null && $billing->countryStateId !== null)) {
            $criteria = new Criteria([$billing->countryId]);
            $criteria->setTitle('context-factory::prospective-billing-country');
            if ($billing->countryStateId !== null) {
                $criteria->getAssociation('states')->addFilter(new EqualsFilter('id', $billing->countryStateId));
            }

            $country = $this->countryRepository->search($criteria, $context)->getEntities()->get($billing->countryId);
            $state = $country?->getStates()?->get($billing->countryStateId ?? '');
        }

        // the country can be deleted after the address was stored, the billing address then falls back to the shipping address
        if ($country === null) {
            return $shippingAddress;
        }

        return $this->createProspectiveAddress($billing, Uuid::fromStringToHex($customerId . '-billing-address'), $customerId, $country, $state);
    }

    private function createProspectiveAddress(ProspectiveAddress $address, string $id, string $customerId, CountryEntity $country, ?CountryStateEntity $state): CustomerAddressEntity
    {
        $entity = new CustomerAddressEntity();
        $entity->assign([
            'id' => $id,
            'customerId' => $customerId,
            'countryId' => $country->getId(),
            'countryStateId' => $state?->getId(),
            'zipcode' => $address->zipcode,
            'city' => $address->city ?? '',
            'street' => $address->street ?? '',
            'firstName' => '',
            'lastName' => '',
            'country' => $country,
            'countryState' => $state,
        ]);

        return $entity;
    }

    /**
     * @codeCoverageIgnore
     *
     * @see \Shopware\Tests\Integration\Core\System\SalesChannel\Context\SalesChannelContextTest
     *
     * @return array{CashRoundingConfig, CashRoundingConfig}
     */
    private function getCashRounding(BaseSalesChannelContext $context, ShippingLocation $shippingLocation): array
    {
        if ($context->getShippingLocation()->getCountry()->getId() === $shippingLocation->getCountry()->getId()) {
            return [$context->getItemRounding(), $context->getTotalRounding()];
        }

        $criteria = new Criteria();
        $criteria->setTitle('context-factory::cash-rounding');
        $criteria->setLimit(1);
        $criteria->addFilter(new EqualsFilter('currencyId', $context->getCurrencyId()));
        $criteria->addFilter(new EqualsFilter('countryId', $shippingLocation->getCountry()->getId()));

        $countryConfig = $this->currencyCountryRepository
            ->search($criteria, $context->getContext())
            ->getEntities()
            ->first();

        if ($countryConfig !== null) {
            return [$countryConfig->getItemRounding(), $countryConfig->getTotalRounding()];
        }

        return [$context->getCurrency()->getItemRounding(), $context->getCurrency()->getTotalRounding()];
    }
}
