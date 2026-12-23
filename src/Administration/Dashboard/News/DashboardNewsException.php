<?php declare(strict_types=1);

namespace Shopware\Administration\Dashboard\News;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('after-sales')]
class DashboardNewsException extends HttpException
{
    final public const UNEXPECTED_STATUS_CODE = 'ADMINISTRATION__DASHBOARD_NEWS_UNEXPECTED_STATUS_CODE';
    final public const FEED_TOO_BIG = 'ADMINISTRATION__DASHBOARD_NEWS_FEED_TOO_BIG';
    final public const UNSUPPORTED_FEED = 'ADMINISTRATION__DASHBOARD_NEWS_UNSUPPORTED_FEED';

    public static function unexpectedStatusCode(int $statusCode): self
    {
        return new self(
            Response::HTTP_BAD_GATEWAY,
            self::UNEXPECTED_STATUS_CODE,
            'The dashboard news feed answered with the status code {{ statusCode }}',
            ['statusCode' => $statusCode]
        );
    }

    public static function feedTooBig(): self
    {
        return new self(
            Response::HTTP_BAD_GATEWAY,
            self::FEED_TOO_BIG,
            'The dashboard news feed is too big'
        );
    }

    public static function unsupportedFeed(): self
    {
        return new self(
            Response::HTTP_BAD_GATEWAY,
            self::UNSUPPORTED_FEED,
            'The dashboard news feed has an unsupported format'
        );
    }
}
