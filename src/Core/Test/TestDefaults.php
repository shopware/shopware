<?php declare(strict_types=1);

namespace Shopware\Core\Test;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 * This class contains some defaults for test case
 */
#[Package('framework')]
class TestDefaults
{
    final public const SALES_CHANNEL = '98432def39fc4624b33213a56b8c944d';
    final public const FALLBACK_CUSTOMER_GROUP = 'cfbd5018d38d41d8adca10d94fc8bdd6';
    // use pre-hashed password, so we don't need to hash in every test, password is `shopware`
    // hashed at the lowest bcrypt cost, so that verifying it is cheap
    final public const HASHED_PASSWORD = '$2y$04$ob08WVGGj4uhhdhx/PhFWOAEJcm/Kjv2JnjQca4RQR2IIQ/RtE4Pe';
}
