<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Routing;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The sales channel context token held in the PHP session.
 *
 * A storefront request (SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST) creates the session
 * and mints the first token. A Store API request declaring `sw-context-source: session` may only
 * resume an existing session, never create one.
 *
 * With `core.systemWideLoginRegistration.isCustomerBoundToSalesChannel` the token lives under a
 * sales channel suffixed key; the plain key mirrors the channel currently browsed.
 *
 * The session also remembers the currency of the storefront domain it was last used on, so a Store
 * API request resolved from it sees the same prices as the page, although it has no domain URL.
 *
 * @internal
 */
#[Package('framework')]
class SessionContextTokenAccessor
{
    public const CONTEXT_SOURCE_SESSION = 'session';

    /**
     * Set on Store API requests whose token comes from the session, so the response omits the token header.
     */
    public const ATTRIBUTE_TOKEN_FROM_SESSION = 'sw-context-token-from-session';

    /**
     * Holds a freshly minted context token on the request that created it, so context resolution can skip guaranteed-empty DB lookups.
     */
    public const ATTRIBUTE_NEW_CONTEXT_TOKEN = 'sw-new-context-token';

    public const SESSION_ID_KEY = 'sessionId';

    /**
     * The currency of the storefront domain the session last browsed, per sales channel.
     */
    public const DOMAIN_CURRENCY_KEY = 'sw-domain-currency-id';

    private const BINDING_CONFIG_KEY = 'core.systemWideLoginRegistration.isCustomerBoundToSalesChannel';

    private const ATTRIBUTE_SESSION_ID = 'sw-context-session-id';

    private readonly string $sessionName;

    /**
     * @param array<string, mixed> $sessionOptions
     */
    public function __construct(
        array $sessionOptions,
        private readonly SystemConfigService $systemConfigService
    ) {
        $this->sessionName = (string) ($sessionOptions['name'] ?? PlatformRequest::FALLBACK_SESSION_NAME);
    }

    public function start(Request $mainRequest, ?Request $currentRequest = null): void
    {
        if (!$this->isStorefrontRequest($mainRequest)) {
            return;
        }

        /** @phpstan-ignore shopware.unsafeRequestHasSession (the storefront deliberately starts its session here) */
        if (!$mainRequest->hasSession()) {
            return;
        }

        $session = $mainRequest->getSession();

        if (!$session->isStarted()) {
            $session->start();
            $session->set(self::SESSION_ID_KEY, $session->getId());
        }

        $salesChannelId = $this->salesChannelIdOf($mainRequest);

        // without a sales channel there is no token to keep, one is minted per request
        $token = $salesChannelId === null ? null : $this->readToken($session, $salesChannelId);

        $isNewToken = false;
        if ($token === null) {
            $token = Random::getAlphanumericString(32);
            $this->writeToken($session, $salesChannelId, $token);
            $isNewToken = true;
        }

        // under binding the plain key may still hold another channel's token
        $session->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $token);

        if ($salesChannelId !== null) {
            $this->rememberDomainCurrency($session, $salesChannelId, $mainRequest);
        }

        $mainRequest->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $token);

        if ($currentRequest !== null && $currentRequest !== $mainRequest) {
            $currentRequest->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $token);
        }

        if ($isNewToken) {
            ($currentRequest ?? $mainRequest)->attributes->set(self::ATTRIBUTE_NEW_CONTEXT_TOKEN, $token);
        }
    }

    /**
     * Declaring the session as context source is a contract: an unusable session fails the request
     * instead of falling back to a fresh token, which a session based client would only see as an
     * empty cart.
     *
     * The request also receives the currency of the storefront domain the session last browsed in this
     * sales channel (SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID), as the storefront resolves
     * its currency from the domain URL, which a Store API request lacks.
     *
     * @return string|null null when the request does not declare the session as its context source
     */
    public function read(Request $request, string $salesChannelId): ?string
    {
        if (!$this->isRequested($request)) {
            return null;
        }

        if ($request->headers->has(PlatformRequest::HEADER_CONTEXT_TOKEN)) {
            throw RoutingException::sessionContextNotResolvable(
                'the request also carries a sw-context-token header; declare either the session or an explicit token as context source, not both'
            );
        }

        if ($request->cookies->get($this->sessionName) === null) {
            throw RoutingException::sessionContextNotResolvable('the request carries no storefront session cookie');
        }

        $session = $this->resume($request);
        $token = null;
        $domainCurrencyId = null;

        if ($session !== null) {
            try {
                $token = $this->readToken($session, $salesChannelId);
                $domainCurrencyId = $this->readDomainCurrency($session, $salesChannelId);
            } finally {
                $this->release($session);
            }
        }

        if ($token === null) {
            throw RoutingException::sessionContextNotResolvable(
                'the session cookie does not resume a storefront session holding a context token for this sales channel'
            );
        }

        if ($domainCurrencyId !== null && !$request->attributes->has(SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID)) {
            $request->attributes->set(SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID, $domainCurrencyId);
        }

        return $token;
    }

    /**
     * Regenerates the session ID with every rotation and leaves the session open: Symfony's
     * AbstractSessionListener only emits the new session cookie for a session that is still started.
     *
     * @return bool whether the request holds the session and it was updated
     */
    public function rotate(Request $request, string $salesChannelId, string $token, bool $destroyOldSession = false): bool
    {
        $session = $this->sessionFor($request);

        if ($session === null) {
            return false;
        }

        // migrate() is a no-op on a closed session, and a Store API request's was released after the read
        if (!$session->isStarted()) {
            $session->start();
        }

        $session->migrate($destroyOldSession);
        $session->set(self::SESSION_ID_KEY, $session->getId());
        $request->attributes->set(self::ATTRIBUTE_SESSION_ID, $session->getId());
        $this->writeToken($session, $salesChannelId, $token);

        $request->headers->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $token);

        if (!$this->isStorefrontRequest($request)) {
            $request->attributes->set(self::ATTRIBUTE_TOKEN_FROM_SESSION, true);
        }

        return true;
    }

    private function isStorefrontRequest(Request $request): bool
    {
        return (bool) $request->attributes->get(SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST);
    }

    private function isRequested(Request $request): bool
    {
        return $request->headers->get(PlatformRequest::HEADER_CONTEXT_SOURCE) === self::CONTEXT_SOURCE_SESSION;
    }

    private function sessionFor(Request $request): ?SessionInterface
    {
        if ($this->isStorefrontRequest($request)) {
            return $request->hasSession(true) ? $request->getSession() : null;
        }

        return $this->resume($request);
    }

    private function resume(Request $request): ?SessionInterface
    {
        if (!$this->isRequested($request) || $request->cookies->get($this->sessionName) === null) {
            return null;
        }

        /** @phpstan-ignore shopware.unsafeRequestHasSession (only reached with a session cookie, so an existing session is resumed and none created) */
        if (!$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();

        if (!$session->isStarted()) {
            $session->start();
        }

        // After a rotation, the incoming cookie still holds the old ID. Follow the ID established by
        // this request while still rejecting sessions minted by strict mode for an unknown cookie.
        $expectedId = $request->attributes->get(self::ATTRIBUTE_SESSION_ID, $request->cookies->get($this->sessionName));
        if ($session->getId() !== $expectedId) {
            $this->release($session);

            return null;
        }

        return $session;
    }

    private function salesChannelIdOf(Request $request): ?string
    {
        $salesChannelId = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);

        if ($salesChannelId === null) {
            $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

            if ($context instanceof SalesChannelContext) {
                $salesChannelId = $context->getSalesChannelId();
            }
        }

        return \is_string($salesChannelId) && $salesChannelId !== '' ? $salesChannelId : null;
    }

    private function tokenKey(?string $salesChannelId): string
    {
        if ($salesChannelId !== null && $this->systemConfigService->getBool(self::BINDING_CONFIG_KEY)) {
            return PlatformRequest::HEADER_CONTEXT_TOKEN . '-' . $salesChannelId;
        }

        return PlatformRequest::HEADER_CONTEXT_TOKEN;
    }

    private function readToken(SessionInterface $session, ?string $salesChannelId): ?string
    {
        $token = $session->get($this->tokenKey($salesChannelId));

        return \is_string($token) && $token !== '' ? $token : null;
    }

    private function writeToken(SessionInterface $session, ?string $salesChannelId, string $token): void
    {
        $session->set($this->tokenKey($salesChannelId), $token);
        $session->set(PlatformRequest::HEADER_CONTEXT_TOKEN, $token);
    }

    private function rememberDomainCurrency(SessionInterface $session, string $salesChannelId, Request $request): void
    {
        $currencyId = $request->attributes->get(SalesChannelRequest::ATTRIBUTE_DOMAIN_CURRENCY_ID);

        if (!\is_string($currencyId) || $currencyId === '') {
            return;
        }

        $currencies = $this->readDomainCurrencies($session);

        if (($currencies[$salesChannelId] ?? null) === $currencyId) {
            return;
        }

        $currencies[$salesChannelId] = $currencyId;
        $session->set(self::DOMAIN_CURRENCY_KEY, $currencies);
    }

    private function readDomainCurrency(SessionInterface $session, string $salesChannelId): ?string
    {
        return $this->readDomainCurrencies($session)[$salesChannelId] ?? null;
    }

    /**
     * @return array<string, string> currency id by sales channel id
     */
    private function readDomainCurrencies(SessionInterface $session): array
    {
        $stored = $session->get(self::DOMAIN_CURRENCY_KEY);
        $currencies = [];

        foreach (\is_array($stored) ? $stored : [] as $salesChannelId => $currencyId) {
            if (\is_string($salesChannelId) && \is_string($currencyId)) {
                $currencies[$salesChannelId] = $currencyId;
            }
        }

        return $currencies;
    }

    /**
     * The native save handler locks the session for as long as it is open.
     */
    private function release(SessionInterface $session): void
    {
        if ($session->isStarted()) {
            $session->save();
        }
    }
}
