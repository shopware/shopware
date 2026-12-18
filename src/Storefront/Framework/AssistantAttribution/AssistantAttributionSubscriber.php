<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\AssistantAttribution;

use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\Cart\Order\CartConvertedEvent;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheKeyEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\KernelListenerPriorities;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('checkout')]
class AssistantAttributionSubscriber implements EventSubscriberInterface
{
    private const COOKIE = 'sw-assistant-attribution';
    private const SESSION_KEY = 'sw_assistant_attribution.';
    private const LANDINGS = ['frontend.home.page', 'frontend.detail.page', 'frontend.navigation.page', 'frontend.search.page', 'frontend.landing.page'];
    private const HOSTS = [
        'chatgpt.com' => 'chatgpt',
        'chat.openai.com' => 'chatgpt',
        'perplexity.ai' => 'perplexity',
        'gemini.google.com' => 'gemini',
        'claude.ai' => 'claude',
        'copilot.microsoft.com' => 'copilot',
        'chat.mistral.ai' => 'mistral',
        'grok.com' => 'grok',
    ];

    public function __construct(
        private readonly RequestStack $requests,
        private readonly ClockInterface $clock,
        private readonly bool $enabled,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CookieGroupCollectEvent::class => 'collectCookies',
            HttpCacheKeyEvent::class => 'onCacheKey',
            KernelEvents::CONTROLLER => ['onController', KernelListenerPriorities::KERNEL_CONTROLLER_EVENT_SCOPE_VALIDATE_POST],
            CartConvertedEvent::class => 'onOrder',
        ];
    }

    public function collectCookies(CookieGroupCollectEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        $group = $event->cookieGroupCollection->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL);
        if (!$group || $group->isRequired || $group->getCookie() !== null) {
            return;
        }

        $entry = new CookieEntry(self::COOKIE);
        $entry->name = 'cookie.groupStatisticalAssistantAttribution';
        $entry->description = 'cookie.groupStatisticalAssistantAttributionDescription';
        $entry->value = '1';
        $entry->expiration = 30;
        $entries = $group->getEntries() ?? new CookieEntryCollection();
        $entries->add($entry);
        $group->setEntries($entries);
    }

    public function onCacheKey(HttpCacheKeyEvent $event): void
    {
        if ($this->hasConsent($event->request) && $this->arrival($event->request) !== null) {
            $event->isCacheable = false;
        }
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->enabled || !$event->isMainRequest() || !\in_array(StorefrontRouteScope::ID, $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, []), true)) {
            return;
        }

        $channel = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);
        if (!\is_string($channel) || $channel === '') {
            return;
        }

        $key = self::SESSION_KEY . $channel;
        if (!$this->hasConsent($request)) {
            if ($request->hasPreviousSession() || ($request->hasSession(true) && $request->getSession()->isStarted())) {
                $request->getSession()->remove($key);
            }

            return;
        }

        if (!\in_array($request->attributes->get('_route'), self::LANDINGS, true)) {
            return;
        }

        $arrival = $this->arrival($request);
        /** @phpstan-ignore shopware.unsafeRequestHasSession (Only an opted-in arrival deliberately opens the Storefront session to persist its source.) */
        if ($arrival === null || !$request->hasSession()) {
            return;
        }

        $request->attributes->set(PlatformRequest::ATTRIBUTE_NO_STORE, true);
        $session = $request->getSession();
        $history = $session->get($key, []);
        $arrival['at'] = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
        $history['version'] = 1;
        $history['first'] ??= $arrival;
        $history['last'] = $arrival;
        if ($arrival['source'] !== 'other') {
            $history['lastAssistant'] = $arrival;
        }

        $session->set($key, $history);
    }

    public function onOrder(CartConvertedEvent $event): void
    {
        $request = $this->requests->getMainRequest();
        if (!$request || !$this->hasConsent($request) || !$request->isMethod(Request::METHOD_POST)
            || $request->attributes->get('_route') !== 'frontend.checkout.finish.order'
            || $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID) !== $event->getSalesChannelContext()->getSalesChannelId()
            || !$event->getConversionContext()->shouldIncludePersistentData()
            || $event->getContext()->getVersionId() !== Defaults::LIVE_VERSION
            || !$request->hasSession(true)
        ) {
            return;
        }

        $history = $request->getSession()->get(self::SESSION_KEY . $event->getSalesChannelContext()->getSalesChannelId());
        if (!isset($history['lastAssistant'])) {
            return;
        }

        $order = $event->getConvertedCart();
        $order['customFields']['sw_assistant_attribution'] = $history;
        $event->setConvertedCart($order);
    }

    private function hasConsent(Request $request): bool
    {
        return $this->enabled && ($request->cookies->all()[self::COOKIE] ?? null) === '1';
    }

    /**
     * @return array{source: string, evidence: string}|null
     */
    private function arrival(Request $request): ?array
    {
        if (!$request->isMethod(Request::METHOD_GET) || $request->isXmlHttpRequest() || $request->headers->get('Sec-Fetch-Dest', 'document') !== 'document') {
            return null;
        }

        if ($request->headers->get('Sec-Fetch-Site') === 'same-origin') {
            return null;
        }

        $source = $request->query->all()['utm_source'] ?? null;
        if (\is_string($source) && trim($source) !== '') {
            $source = strtolower(trim($source));

            return [
                'source' => \in_array($source, self::HOSTS, true) ? $source : $this->classifyHost($source),
                'evidence' => 'utm_source',
            ];
        }

        $referrer = $request->headers->get('Referer');
        if (!$referrer || !filter_var($referrer, \FILTER_VALIDATE_URL)) {
            return null;
        }

        $url = parse_url($referrer);
        if (!isset($url['host'], $url['scheme']) || isset($url['user']) || !\in_array(strtolower($url['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower($url['host']);
        if ($host === $request->getHost()) {
            return null;
        }

        return ['source' => $this->classifyHost($host), 'evidence' => 'referrer'];
    }

    private function classifyHost(string $host): string
    {
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return self::HOSTS[$host] ?? 'other';
    }
}
