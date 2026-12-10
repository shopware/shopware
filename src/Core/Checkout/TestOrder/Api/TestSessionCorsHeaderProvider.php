<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder\Api;

use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Framework\Api\Cors\CorsHeaderProviderInterface;
use Shopware\Core\Framework\Api\Cors\CorsHeaders;
use Shopware\Core\Framework\Log\Package;

/**
 * Lets browser-based headless frontends send the test session token with their Store API requests.
 * The header is never part of a response, so it is only allowed, not exposed.
 *
 * @internal
 */
#[Package('checkout')]
final class TestSessionCorsHeaderProvider implements CorsHeaderProviderInterface
{
    public function provide(CorsHeaders $headers): void
    {
        $headers->addAllowed(CheckoutTestMode::HEADER);
    }
}
