<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Shopware\Core\Framework\Log\Package;

/**
 * How the services of the Layout overview read a stored date, so each of them reads it the same way. The value of a
 * default layout is read by {@see \Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutDefaultReader}.
 *
 * @internal
 */
#[Package('framework')]
final class LayoutOverviewValues
{
    /**
     * @param string $value a date as the database stores it, in UTC
     */
    public static function formatDate(string $value): string
    {
        return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }
}
