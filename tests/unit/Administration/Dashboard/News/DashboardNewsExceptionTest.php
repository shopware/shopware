<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\Dashboard\News;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Administration\Dashboard\News\DashboardNewsException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DashboardNewsException::class)]
class DashboardNewsExceptionTest extends TestCase
{
    public function testUnexpectedStatusCode(): void
    {
        $exception = DashboardNewsException::unexpectedStatusCode(503);

        static::assertSame(Response::HTTP_BAD_GATEWAY, $exception->getStatusCode());
        static::assertSame('ADMINISTRATION__DASHBOARD_NEWS_UNEXPECTED_STATUS_CODE', $exception->getErrorCode());
        static::assertSame('The dashboard news feed answered with the status code 503', $exception->getMessage());
        static::assertSame(['statusCode' => 503], $exception->getParameters());
    }

    public function testFeedTooBig(): void
    {
        $exception = DashboardNewsException::feedTooBig();

        static::assertSame(Response::HTTP_BAD_GATEWAY, $exception->getStatusCode());
        static::assertSame('ADMINISTRATION__DASHBOARD_NEWS_FEED_TOO_BIG', $exception->getErrorCode());
        static::assertSame('The dashboard news feed is too big', $exception->getMessage());
    }

    public function testUnsupportedFeed(): void
    {
        $exception = DashboardNewsException::unsupportedFeed();

        static::assertSame(Response::HTTP_BAD_GATEWAY, $exception->getStatusCode());
        static::assertSame('ADMINISTRATION__DASHBOARD_NEWS_UNSUPPORTED_FEED', $exception->getErrorCode());
        static::assertSame('The dashboard news feed has an unsupported format', $exception->getMessage());
    }
}
