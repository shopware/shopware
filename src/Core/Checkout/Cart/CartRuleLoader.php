<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Cart;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\Exception\CartTokenNotFoundException;
use Shopware\Core\Checkout\Cart\Extension\CheckoutCartRuleLoaderExtension;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\AbstractTaxDetector;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\AbstractTranslator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\FloatComparator;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Profiling\Profiler;
use Shopware\Core\System\Country\CountryDefinition;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\Tax\TaxCollection;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Service\ResetInterface;

#[Package('checkout')]
class CartRuleLoader implements ResetInterface
{
    private const MAX_ITERATION = 7;

    private ?RuleCollection $rules = null;

    /**
     * @var array<string, float>
     */
    private array $currencyFactor = [];

    /**
     * @internal
     */
    public function __construct(
        private readonly AbstractCartPersister $cartPersister,
        private readonly Processor $processor,
        private readonly LoggerInterface $logger,
        private readonly CacheInterface $cache,
        private readonly AbstractRuleLoader $ruleLoader,
        private readonly AbstractTaxDetector $taxDetector,
        private readonly Connection $connection,
        private readonly CartFactory $cartFactory,
        private readonly ExtensionDispatcher $extensions,
        private readonly AbstractTranslator $translator,
    ) {
    }

    public function loadByToken(SalesChannelContext $context, string $cartToken): RuleLoaderResult
    {
        try {
            $cart = $this->cartPersister->load($cartToken, $context);

            return $this->load($context, $cart, new CartBehavior($context->getPermissions()), false);
        } catch (CartTokenNotFoundException) {
            return $this->loadNew($context, $cartToken);
        }
    }

    /**
     * @internal
     */
    public function loadNew(SalesChannelContext $context, string $cartToken): RuleLoaderResult
    {
        $cart = $this->cartFactory->createNew($cartToken);

        return $this->load($context, $cart, new CartBehavior($context->getPermissions()), true);
    }

    public function loadByCart(SalesChannelContext $context, Cart $cart, CartBehavior $behaviorContext, bool $isNew = false): RuleLoaderResult
    {
        return $this->load($context, $cart, $behaviorContext, $isNew);
    }

    public function reset(): void
    {
        $this->rules = null;
    }

    public function invalidate(): void
    {
        $this->reset();
        $this->cache->delete(CachedRuleLoader::CACHE_KEY);
    }

    private function load(SalesChannelContext $context, Cart $cart, CartBehavior $behaviorContext, bool $new): RuleLoaderResult
    {
        return Profiler::trace('cart-rule-loader', function () use ($context, $cart, $behaviorContext, $new) {
            $deferredErrorIds = Feature::isActive('DEFERRED_CART_ERRORS') ? $cart->getErrors()->getKeys() : [];

            $timestamps = $cart->getLineItems()->fmap(static fn (LineItem $lineItem): ?string => $lineItem->getDataTimestamp()?->format(Defaults::STORAGE_DATE_TIME_FORMAT));
            $dataHashes = $cart->getLineItems()->fmap(static fn (LineItem $lineItem): ?string => $lineItem->getDataContextHash());

            $result = $this->extensions->publish(
                name: CheckoutCartRuleLoaderExtension::NAME,
                extension: new CheckoutCartRuleLoaderExtension($context, $cart, $behaviorContext, $new),
                function: $this->_load(...),
            );

            $cart = $result->getCart();

            $this->translateCartErrors($cart->getErrors(), $context);

            // save the cart if errors exist, so the errors get persisted
            if ($this->updated($cart, $timestamps, $dataHashes)
                || $cart->getErrorHash() !== $cart->getErrors()->getUniqueHash()
                || $deferredErrorIds !== []
            ) {
                $errors = $cart->getErrors();
                if ($deferredErrorIds !== []) {
                    $cart->setErrors($errors->filter(static fn (Error $error): bool => !\in_array($error->getId(), $deferredErrorIds, true)));
                }

                $cart->setErrorHash($cart->getErrors()->getUniqueHash());
                try {
                    $this->cartPersister->save($cart, $context);
                } finally {
                    $cart->setErrors($errors);
                }
            }

            return $result;
        });
    }

    private function _load(SalesChannelContext $salesChannelContext, Cart $originalCart, CartBehavior $cartBehavior, bool $new): RuleLoaderResult
    {
        $rules = $this->loadRules($salesChannelContext->getContext());

        // save all rules for later usage
        $all = $rules;

        // For existing carts filter rules to only contain the rules from the current cart
        if ($new === false) {
            $rules = $rules->filter(
                static fn (RuleEntity $rule): bool => \in_array($rule->getId(), $originalCart->getRuleIds(), true)
            );
        }

        // update rules in current context
        $salesChannelContext->setRuleIds($rules->getIds());
        $salesChannelContext->setAreaRuleIds($rules->getIdsByArea());

        $result = $this->calculateWithBillingTaxesIfDigitalOnly($salesChannelContext, $originalCart, $cartBehavior, $rules, $all);
        $rules = $result->getMatchingRules();

        $index = 0;
        foreach ($rules as $rule) {
            ++$index;
            $this->logger->info(
                \sprintf('#%d Rule detection: %s with priority %d (id: %s)', $index, $rule->getName(), $rule->getPriority(), $rule->getId())
            );
        }

        $salesChannelContext->setRuleIds($rules->getIds());
        $salesChannelContext->setAreaRuleIds($rules->getIdsByArea());

        return $result;
    }

    /**
     * A cart whose products and custom line items are all digital is taxed by the billing address, any other cart by the shipping address.
     * Afterwards the context gets the shipping taxes back, also when the calculation fails, so product prices outside the cart keep them.
     */
    private function calculateWithBillingTaxesIfDigitalOnly(SalesChannelContext $salesChannelContext, Cart $originalCart, CartBehavior $cartBehavior, RuleCollection $rules, RuleCollection $all): RuleLoaderResult
    {
        $shippingTaxRules = $salesChannelContext->getTaxRules();
        $shippingTaxState = $salesChannelContext->getTaxState();
        $billingTaxRules = $salesChannelContext->getBillingTaxRules();
        $usesBillingTaxes = false;
        // a tax-free order does not tell whether its prices would be gross or net
        $keptTaxState = $cartBehavior->hasPermission(CheckoutPermissions::KEEP_ORDER_TAX_STATE) && $shippingTaxState !== CartPrice::TAX_STATE_FREE
            ? $shippingTaxState
            : null;

        try {
            // stored products already know their type, so their data context hash stays valid and they are not loaded again
            if ($billingTaxRules !== null && $this->isDigitalOnly($originalCart)) {
                $usesBillingTaxes = true;
                $this->useBillingTaxes($salesChannelContext, $billingTaxRules, $keptTaxState);
            }

            // start first cart calculation to have all objects enriched
            $cart = $this->processor->process($originalCart, $salesChannelContext, $cartBehavior);

            // new products know their type only after the first calculation
            if ($billingTaxRules !== null && $this->isDigitalOnly($cart) !== $usesBillingTaxes) {
                $usesBillingTaxes = !$usesBillingTaxes;
                if ($usesBillingTaxes) {
                    $this->useBillingTaxes($salesChannelContext, $billingTaxRules, $keptTaxState);
                } else {
                    $this->useTaxes($salesChannelContext, $shippingTaxRules, $shippingTaxState);
                }
            }

            $result = $this->calculateUntilRulesMatch($salesChannelContext, $cart, $cartBehavior, $rules, $all);
            $taxCountry = $usesBillingTaxes ? $this->getBillingCountry($salesChannelContext) : $salesChannelContext->getShippingLocation()->getCountry();

            return new RuleLoaderResult(
                $this->validateTaxFree($salesChannelContext, $result->getCart(), $cartBehavior, $taxCountry, $keptTaxState),
                $result->getMatchingRules(),
            );
        } finally {
            if ($usesBillingTaxes) {
                $this->useTaxes($salesChannelContext, $shippingTaxRules, $shippingTaxState);
            }
        }
    }

    private function calculateUntilRulesMatch(SalesChannelContext $salesChannelContext, Cart $cart, CartBehavior $cartBehavior, RuleCollection $rules, RuleCollection $all): RuleLoaderResult
    {
        $iteration = 1;
        do {
            $compare = $cart;

            if ($iteration > self::MAX_ITERATION) {
                break;
            }

            // filter rules which matches to current scope
            $rules = $rules->filterMatchingRules($cart, $salesChannelContext);

            // update matching rules in context
            $salesChannelContext->setRuleIds($rules->getIds());
            $salesChannelContext->setAreaRuleIds($rules->getIdsByArea());

            // calculate cart again
            $cart = $this->processor->process($cart, $salesChannelContext, $cartBehavior);

            // check if the cart changed, in this case we have to recalculate the cart again
            $recalculate = $this->cartChanged($cart, $compare);

            // check if rules changed for the last calculated cart, in this case we have to recalculate
            $ruleCompare = $all->filterMatchingRules($cart, $salesChannelContext);

            if (!$rules->equals($ruleCompare)) {
                $recalculate = true;
                $rules = $ruleCompare;
            }

            ++$iteration;
        } while ($recalculate);

        return new RuleLoaderResult($cart, $rules);
    }

    private function loadRules(Context $context): RuleCollection
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        return $this->rules = $this->ruleLoader->load($context)->filterForContext();
    }

    private function cartChanged(Cart $previous, Cart $current): bool
    {
        $previousLineItems = $previous->getLineItems();
        $currentLineItems = $current->getLineItems();

        return $previousLineItems->count() !== $currentLineItems->count()
            || $previous->getPrice()->getTotalPrice() !== $current->getPrice()->getTotalPrice()
            || $previousLineItems->getKeys() !== $currentLineItems->getKeys()
            || $previousLineItems->getTypes() !== $currentLineItems->getTypes();
    }

    private function isDigitalOnly(Cart $cart): bool
    {
        // a custom line item is shipped like a product unless it is digital
        $goods = array_filter(
            $cart->getLineItems()->getFlat(),
            static fn (LineItem $item): bool => \in_array($item->getType(), IntraCommunityTaxResolver::GOODS_LINE_ITEM_TYPES, true)
        );

        return array_any($goods, static fn (LineItem $item): bool => $item->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE)
            && array_all($goods, static fn (LineItem $item): bool => $item->isProductType(ProductDefinition::TYPE_DIGITAL));
    }

    private function useTaxes(SalesChannelContext $context, TaxCollection $taxRules, string $taxState): void
    {
        $context->assign(['taxRules' => $taxRules]);
        $context->setTaxState($taxState);
    }

    private function useBillingTaxes(SalesChannelContext $context, TaxCollection $billingTaxRules, ?string $keptTaxState): void
    {
        $this->useTaxes($context, $billingTaxRules, $this->getBillingTaxState($context, $keptTaxState));
    }

    /**
     * Billing tax rules are only set for a customer with a billing address
     */
    private function getBillingCountry(SalesChannelContext $context): CountryEntity
    {
        return $context->getCustomer()?->getActiveBillingAddress()?->getCountry() ?? $context->getShippingLocation()->getCountry();
    }

    /**
     * Decided like TaxDetector::getTaxState() decides the one of the shipping country, so the rules match the billing tax state.
     */
    private function getBillingTaxState(SalesChannelContext $context, ?string $keptTaxState): string
    {
        $billingCountry = $this->getBillingCountry($context);
        $isTaxFree = $context->getCustomer()?->getAccountType() === CustomerEntity::ACCOUNT_TYPE_BUSINESS
            ? $this->taxDetector->isCompanyTaxFree($context, $billingCountry)
            : $billingCountry->getCustomerTax()->getEnabled();

        if ($isTaxFree) {
            return CartPrice::TAX_STATE_FREE;
        }

        return $keptTaxState ?? $this->getCustomerGroupTaxState($context);
    }

    private function getCustomerGroupTaxState(SalesChannelContext $context): string
    {
        return $this->taxDetector->useGross($context) ? CartPrice::TAX_STATE_GROSS : CartPrice::TAX_STATE_NET;
    }

    private function detectTaxType(SalesChannelContext $context, CountryEntity $country, float $cartNetAmount, ?string $keptTaxState): string
    {
        $currency = $context->getCurrency();
        $currencyTaxFreeAmount = $currency->getTaxFreeFrom();
        $isReachedCurrencyTaxFreeAmount = $currencyTaxFreeAmount > 0 && $cartNetAmount >= $currencyTaxFreeAmount;

        if ($isReachedCurrencyTaxFreeAmount) {
            return CartPrice::TAX_STATE_FREE;
        }

        if ($context->getCustomer()?->getAccountType() === CustomerEntity::ACCOUNT_TYPE_BUSINESS) {
            $isReachedCompanyTaxFreeAmount = $this->taxDetector->isCompanyTaxFree($context, $country)
                && $this->isReachedCountryTaxFreeAmount($context, $country, $cartNetAmount, CountryDefinition::TYPE_COMPANY_TAX_FREE);

            if ($isReachedCompanyTaxFreeAmount) {
                return CartPrice::TAX_STATE_FREE;
            }
        } else {
            $isReachedCustomerTaxFreeAmount = $country->getCustomerTax()->getEnabled() && $this->isReachedCountryTaxFreeAmount($context, $country, $cartNetAmount);

            if ($isReachedCustomerTaxFreeAmount) {
                return CartPrice::TAX_STATE_FREE;
            }
        }

        return $keptTaxState ?? $this->getCustomerGroupTaxState($context);
    }

    /**
     * @param array<string, string> $timestamps
     * @param array<string, string> $dataHashes
     */
    private function updated(Cart $cart, array $timestamps, array $dataHashes): bool
    {
        foreach ($cart->getLineItems() as $lineItem) {
            $lineItemId = $lineItem->getId();
            if (!isset($timestamps[$lineItemId], $dataHashes[$lineItemId])) {
                return true;
            }

            $original = $timestamps[$lineItemId];

            $timestamp = $lineItem->getDataTimestamp() !== null ? $lineItem->getDataTimestamp()->format(Defaults::STORAGE_DATE_TIME_FORMAT) : null;

            if ($original !== $timestamp) {
                return true;
            }

            if ($dataHashes[$lineItemId] !== $lineItem->getDataContextHash()) {
                return true;
            }
        }

        return \count($timestamps) !== $cart->getLineItems()->count();
    }

    private function isReachedCountryTaxFreeAmount(
        SalesChannelContext $context,
        CountryEntity $country,
        float $cartNetAmount = 0,
        string $taxFreeType = CountryDefinition::TYPE_CUSTOMER_TAX_FREE
    ): bool {
        $countryTaxFreeLimit = $taxFreeType === CountryDefinition::TYPE_CUSTOMER_TAX_FREE ? $country->getCustomerTax() : $country->getCompanyTax();
        if (!$countryTaxFreeLimit->getEnabled()) {
            return false;
        }

        $countryTaxFreeLimitAmount = $countryTaxFreeLimit->getAmount() / $this->fetchCurrencyFactor($countryTaxFreeLimit->getCurrencyId(), $context);

        $currency = $context->getCurrency();

        $cartNetAmount /= $this->fetchCurrencyFactor($currency->getId(), $context);

        // currency taxFreeAmount === 0.0 mean currency taxFreeFrom is disabled
        return $currency->getTaxFreeFrom() === 0.0 && FloatComparator::greaterThanOrEquals($cartNetAmount, $countryTaxFreeLimitAmount);
    }

    private function fetchCurrencyFactor(string $currencyId, SalesChannelContext $context): float
    {
        if ($currencyId === Defaults::CURRENCY) {
            return 1;
        }

        $currency = $context->getCurrency();
        if ($currencyId === $currency->getId()) {
            return $currency->getFactor();
        }

        if (\array_key_exists($currencyId, $this->currencyFactor)) {
            return $this->currencyFactor[$currencyId];
        }

        $currencyFactor = $this->connection->fetchOne(
            'SELECT `factor` FROM `currency` WHERE `id` = :currencyId',
            ['currencyId' => Uuid::fromHexToBytes($currencyId)]
        );

        if (!$currencyFactor) {
            throw CartException::currencyCannotBeFound();
        }

        return $this->currencyFactor[$currencyId] = (float) $currencyFactor;
    }

    private function validateTaxFree(SalesChannelContext $context, Cart $cart, CartBehavior $behaviorContext, CountryEntity $taxCountry, ?string $keptTaxState): Cart
    {
        $totalCartNetAmount = $cart->getPrice()->getPositionPrice();
        if ($context->getTaxState() === CartPrice::TAX_STATE_GROSS) {
            $totalCartNetAmount -= $cart->getLineItems()->getPrices()->getCalculatedTaxes()->getAmount();
        }
        $taxState = $this->detectTaxType($context, $taxCountry, $totalCartNetAmount, $keptTaxState);
        $previous = $context->getTaxState();
        if ($taxState === $previous) {
            return $cart;
        }

        $context->setTaxState($taxState);
        $cart->setData(null);
        $cart = $this->processor->process($cart, $context, $behaviorContext);
        if ($previous !== CartPrice::TAX_STATE_FREE) {
            $context->setTaxState($previous);
        }

        return $cart;
    }

    private function translateCartErrors(ErrorCollection $errorCollection, SalesChannelContext $context): void
    {
        foreach ($errorCollection as $error) {
            $parameters = [];

            foreach ($error->getParameters() as $key => $value) {
                $parameters['%' . $key . '%'] = $value;
            }

            $translatedMessage = $this->translator->trans(
                'checkout.' . $error->getMessageKey(),
                $parameters,
                null,
                $context->getLanguageInfo()->localeCode
            );

            $error->setTranslatedMessage($translatedMessage);
        }
    }
}
