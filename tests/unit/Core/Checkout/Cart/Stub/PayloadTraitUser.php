<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart\Stub;

use Shopware\Core\Checkout\Cart\PayloadTrait;
use Shopware\Core\Framework\Struct\Struct;

/**
 * @internal
 */
class PayloadTraitUser extends Struct
{
    use PayloadTrait {
        getUnprotectedPayload as public;
    }

    public function getApiAlias(): string
    {
        return 'payload_trait_user';
    }
}
