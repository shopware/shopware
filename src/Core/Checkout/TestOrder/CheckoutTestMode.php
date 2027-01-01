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
     * Payload key and token claim that tell apps the context has {@see self::STATE}.
     *
     * @internal
     */
    final public const APP_SIGNAL = 'testMode';
}
