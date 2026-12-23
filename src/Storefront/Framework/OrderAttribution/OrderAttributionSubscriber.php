<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\OrderAttribution;

use Shopware\Core\Checkout\Cart\Order\CartConvertedEvent;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Offers the consent for the `OrderAttribution` plugin and saves what the plugin collected on the order.
 *
 * @internal
 */
#[Package('checkout')]
class OrderAttributionSubscriber implements EventSubscriberInterface
{
    private const CONSENT_COOKIE = 'order-attribution-enabled';

    private const ATTRIBUTION_COOKIE = 'order-attribution';

    private const FIELDS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'referrer'];

    private const AI_ASSISTANTS = [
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
        private readonly RequestStack $requestStack,
        private readonly SystemConfigService $systemConfigService,
        private readonly CustomFieldService $customFieldService,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CookieGroupCollectEvent::class => 'offerCookie',
            CartConvertedEvent::class => 'addCustomFields',
        ];
    }

    public function offerCookie(CookieGroupCollectEvent $event): void
    {
        $cookieGroup = $event->cookieGroupCollection->get(CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL);
        if (!$cookieGroup || !$this->isEnabled($event->getSalesChannelContext())) {
            return;
        }

        $entries = $cookieGroup->getEntries();
        if ($entries === null) {
            $entries = new CookieEntryCollection();
            $cookieGroup->setEntries($entries);
        }

        $entry = new CookieEntry(self::CONSENT_COOKIE);
        $entry->name = 'cookie.groupStatisticalOrderAttribution';
        $entry->description = 'cookie.groupStatisticalOrderAttributionDescription';
        $entry->value = '1';
        $entry->expiration = 30;

        $entries->add($entry);
    }

    public function addCustomFields(CartConvertedEvent $event): void
    {
        $request = $this->requestStack->getMainRequest();

        // The event is also dispatched for orders of the Store API and the Administration, and when an order is edited
        if ($request?->attributes->get('_route') !== 'frontend.checkout.finish.order'
            || !$event->getConversionContext()->shouldIncludePersistentData()
            || !$this->isEnabled($event->getSalesChannelContext())
        ) {
            return;
        }

        $customFields = $this->getCustomFields($request->cookies->all());
        if ($customFields === []) {
            return;
        }

        $order = $event->getConvertedCart();
        $order['customFields'] = ($order['customFields'] ?? []) + $customFields;
        $event->setConvertedCart($order);
    }

    private function isEnabled(SalesChannelContext $context): bool
    {
        return $this->systemConfigService->getBool('core.cart.orderAttributionEnabled', $context->getSalesChannelId());
    }

    /**
     * @param array<string, mixed> $cookies
     *
     * @return array<string, string>
     */
    private function getCustomFields(array $cookies): array
    {
        $attribution = $cookies[self::ATTRIBUTION_COOKIE] ?? null;
        if (($cookies[self::CONSENT_COOKIE] ?? null) !== '1' || !\is_string($attribution)) {
            return [];
        }

        $attribution = json_decode($attribution, true);
        if (!\is_array($attribution)) {
            return [];
        }

        $customFields = [];
        foreach (self::FIELDS as $field) {
            $value = $attribution[$field] ?? null;
            $value = \is_string($value) ? trim($value) : '';

            if ($this->isValid($field, $value)) {
                $customFields['sw_' . $field] = $value;
            }
        }

        $source = $customFields['sw_utm_source'] ?? $customFields['sw_referrer'] ?? null;
        if ($source !== null) {
            $customFields = ['sw_referral_source' => $this->normalizeSource($source), ...$customFields];
        }

        // A merchant can delete, deactivate or replace the fields, which must not prevent the order
        return array_filter(
            $customFields,
            fn (string $name): bool => $this->customFieldService->getCustomField($name) instanceof LongTextField,
            \ARRAY_FILTER_USE_KEY
        );
    }

    private function isValid(string $field, string $value): bool
    {
        if (preg_match('/^\P{Cc}{1,255}$/Du', $value) !== 1) {
            return false;
        }

        return $field !== 'referrer' || filter_var($value, \FILTER_VALIDATE_DOMAIN, \FILTER_FLAG_HOSTNAME) !== false;
    }

    private function normalizeSource(string $source): string
    {
        $source = preg_replace('/^www\./', '', mb_strtolower($source)) ?? $source;

        return self::AI_ASSISTANTS[$source] ?? $source;
    }
}
