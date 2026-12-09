<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Util;

use Shopware\Core\Framework\Log\Package;

/**
 * Common time spans in seconds, e.g. for a TTL or an interval.
 */
#[Package('framework')]
final class TimeUnit
{
    public const MINUTE_IN_SECONDS = 60;
    public const HOUR_IN_SECONDS = 3600;
    public const DAY_IN_SECONDS = 86400;
    public const WEEK_IN_SECONDS = 604800;
}
