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
     *
     * @internal
     */
    final public const SESSION_KEY = 'sw-test-session';

    /**
     * Payload key and token claim that tell apps the context has {@see self::STATE}.
     *
     * @internal
     */
    final public const APP_SIGNAL = 'testMode';
}
