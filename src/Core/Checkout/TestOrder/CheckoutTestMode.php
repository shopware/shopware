<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder;

use Shopware\Core\Framework\Log\Package;

/**
 * Names shared by everything that starts, carries or reads a test checkout.
 * An order placed while the sales channel context has the `test-mode` state is persisted with `order.isTest`.
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
final class CheckoutTestMode
{
    /**
     * Context state of a checkout whose orders become test orders.
     * Payment handlers and the templates of uncached pages, like checkout, account and finish, may read it; cart processors and rules never do.
     * Cacheable pages and their ESI fragments, like header and footer, must not depend on it,
     * because neither the HTTP cache key nor the cache cookie contains it: their JavaScript reads the {@see self::MARKER_COOKIE} instead.
     */
    final public const STATE = 'test-mode';

    /**
     * Store API header that carries a test session token for headless frontends.
     */
    final public const HEADER = 'sw-test-session';

    /**
     * Storefront session attribute that marks a test session.
     */
    final public const SESSION_KEY = 'sw-test-session';

    /**
     * Plain, session-scoped cookie that tells storefront JavaScript on cached pages that a test session is active.
     * It is a display hint only: the session attribute decides whether an order becomes a test order.
     */
    final public const MARKER_COOKIE = 'sw-test-session';

    /**
     * Key of the boolean `true` that app payloads with a sales channel context and the app storefront token carry,
     * only while the context has the {@see self::STATE} state. It is absent otherwise.
     */
    final public const APP_SIGNAL = 'testMode';
}
