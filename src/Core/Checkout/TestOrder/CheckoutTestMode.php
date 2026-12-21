<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder;

use Shopware\Core\Framework\Log\Package;

/**
 * Names shared by the test checkout.
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
final class CheckoutTestMode
{
    /**
     * Context state of a checkout whose orders become test orders.
     * Cacheable pages must not depend on it: the HTTP cache doesn't vary on it.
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
