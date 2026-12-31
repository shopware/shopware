<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Cache\Http;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Price\TaxRuleFingerprint;
use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheCookieEvent;
use Shopware\Core\Framework\Adapter\Cache\Http\Extension\CacheHashRequiredExtension;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
class CacheHeadersService
{
    public const LOGGED_IN_STATE_LOGGED_IN = 'logged-in';
    public const LOGGED_IN_STATE_GUEST = 'guest';
    public const LOGGED_IN_STATE_NOT_LOGGED_IN = 'not-logged-in';

    /**
     * @param array<string> $cookies
     *
     * @internal
     */
    public function __construct(
        private readonly ExtensionDispatcher $extensions,
        private readonly CacheRelevantRulesResolver $ruleResolver,
        private readonly array $cookies,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly HttpCacheVariantHeaders $variantHeaders,
    ) {
    }

    public function applyCacheHeaders(Request $request, SalesChannelContext $context, Response $response): void
    {
        $response->headers->set(PlatformRequest::HEADER_LANGUAGE_ID, $context->getLanguageId());
        $response->headers->set(PlatformRequest::HEADER_CURRENCY_ID, $context->getCurrencyId());

        $newVaryArray = array_merge($response->getVary(), $this->variantHeaders->all($request));
        $newVaryArray = array_unique(array_map(static fn (string $v): string => \trim($v), $newVaryArray));

        $response->setVary($newVaryArray);
    }

    public function applyCacheHash(Request $request, SalesChannelContext $context, Cart $cart, Response $response): ?HttpCacheCookieEvent
    {
        $isCacheHashRequired = $this->extensions->publish(
            CacheHashRequiredExtension::NAME,
            new CacheHashRequiredExtension($request, $context, $cart),
            $this->isCacheHashRequired(...),
        );

        if (!$isCacheHashRequired) {
            if ($request->cookies->has(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE)) {
                $response->headers->removeCookie(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE);
                $response->headers->clearCookie(
                    name: HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE,
                    secure: $request->isSecure(),
                );
            }

            return null;
        }

        $event = $this->buildCacheHash($request, $context);
        $newValue = $event->getHash();

        if ($request->cookies->get(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, '') !== $newValue) {
            $cookie = Cookie::create(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, $newValue);
            $cookie->setSecureDefault($request->isSecure());

            $response->headers->setCookie($cookie);
        }

        $response->headers->set(HttpCacheKeyGenerator::CONTEXT_CACHE_COOKIE, $newValue);

        return $event;
    }

    private function buildCacheHash(Request $request, SalesChannelContext $context): HttpCacheCookieEvent
    {
        $ruleAreas = $this->ruleResolver->resolveRuleAreas($request, $context);

        if (Feature::isActive('PERFORMANCE_TWEAKS') || Feature::isActive('CACHE_REWORK')) {
            $ruleIds = $context->getRuleIdsByAreas($ruleAreas);
        } else {
            $ruleIds = $context->getRuleIds();
        }

        $ruleIds = array_unique($ruleIds);
        sort($ruleIds);

        $customer = $context->getCustomer();

        // Must not depend on the route scope: storefront and Store API share the sw-cache-hash cookie on a domain,
        // so a Store API client on a storefront page would otherwise overwrite the storefront's cookie on every call.
        $parts = [
            HttpCacheCookieEvent::RULE_IDS => $ruleIds,
            HttpCacheCookieEvent::VERSION_ID => $context->getVersionId(),
            HttpCacheCookieEvent::CURRENCY_ID => $context->getCurrencyId(),
            HttpCacheCookieEvent::TAX_STATE => $context->getTaxState(),
            HttpCacheCookieEvent::LOGGED_IN_STATE => match (true) {
                $customer === null => self::LOGGED_IN_STATE_NOT_LOGGED_IN,
                $customer->getGuest() => self::LOGGED_IN_STATE_GUEST,
                default => self::LOGGED_IN_STATE_LOGGED_IN,
            },
            HttpCacheCookieEvent::LANGUAGE_ID => $context->getLanguageId(),
        ];

        $taxRuleFingerprint = TaxRuleFingerprint::build($context);
        if ($taxRuleFingerprint !== null) {
            $parts[HttpCacheCookieEvent::TAX_RULES] = $taxRuleFingerprint;
        }

        foreach ($this->cookies as $cookie) {
            if ($request->cookies->has($cookie)) {
                $parts[$cookie] = $request->cookies->get($cookie);
            }
        }

        $event = new HttpCacheCookieEvent($request, $context, $parts);
        $this->dispatcher->dispatch($event);

        return $event;
    }

    private function isCacheHashRequired(Request $request, SalesChannelContext $salesChannelContext, Cart $cart): bool
    {
        if ($salesChannelContext->getCustomer() !== null) {
            // cache hash is required for logged in customers
            return true;
        }

        if ($salesChannelContext->getProspectiveCustomer() !== null) {
            // rules match the address of a visitor without a customer like the address of a logged in customer
            return true;
        }

        if ($cart->getLineItems()->count() > 0) {
            // cache hash is required for filled carts
            return true;
        }

        $defaultCurrencyId = $salesChannelContext->getSalesChannel()->getCurrencyId();
        if (!Feature::isActive('CACHE_REWORK')) {
            // The storefront domain already varies the cache by its configured currency.
            $defaultCurrencyId = $request->attributes->getString(SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID) ?: $defaultCurrencyId;
        }

        if ($salesChannelContext->getCurrencyId() !== $defaultCurrencyId) {
            return true;
        }

        // Visitor can patch context with values that change the response for the cacheable routes
        // (tax state, country, payment method, shipping method conditioned rules)
        if ($salesChannelContext->getShippingLocation()->getCountry()->getId()
            !== $salesChannelContext->getSalesChannel()->getCountryId()
        ) {
            return true;
        }

        if ($salesChannelContext->getShippingLocation()->getState() !== null
            && TaxRuleFingerprint::derivesPricesFromTaxRates($salesChannelContext)
        ) {
            return true;
        }

        if ($salesChannelContext->getPaymentMethod()->getId()
            !== $salesChannelContext->getSalesChannel()->getPaymentMethodId()
        ) {
            return true;
        }

        if ($salesChannelContext->getShippingMethod()->getId()
            !== $salesChannelContext->getSalesChannel()->getShippingMethodId()
        ) {
            return true;
        }

        // sw-language-id is part of the cache key, so only a persisted context language needs the hash.
        // Storefront requests always carry the header, set from their domain.
        if ($salesChannelContext->getLanguageId() !== $salesChannelContext->getSalesChannel()->getLanguageId()
            && $salesChannelContext->getLanguageId() !== (string) $request->headers->get(PlatformRequest::HEADER_LANGUAGE_ID, '')
        ) {
            return true;
        }

        // check if cache relevant cookies are set
        foreach ($this->cookies as $cookie) {
            if ($request->cookies->has($cookie)) {
                return true;
            }
        }

        return false;
    }
}
