<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Health;

use Shopware\Core\Framework\Log\Package;

/**
 * What a reactivation did, read from the row it locked.
 *
 * @internal
 */
#[Package('framework')]
enum ReactivationOutcome
{
    case Reactivated;
    case Unchanged;
    case RefusedOperatorDisabled;
}
