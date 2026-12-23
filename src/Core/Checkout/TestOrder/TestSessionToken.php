<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder;

use Shopware\Core\Framework\JWT\Struct\JWTStruct;
use Shopware\Core\Framework\Log\Package;

/**
 * Starts a test session in the sales channel it is bound to, until it expires.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('checkout')]
class TestSessionToken extends JWTStruct
{
    public string $salesChannelId;
}
