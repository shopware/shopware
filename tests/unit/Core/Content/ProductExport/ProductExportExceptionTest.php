<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ProductExportException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\Exception\SalesChannelNotFoundException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportException::class)]
class ProductExportExceptionTest extends TestCase
{
    public function testTemplateBodyNotSet(): void
    {
        $exception = ProductExportException::templateBodyNotSet();
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame('PRODUCT_EXPORT__TEMPLATE_BODY_NOT_SET', $exception->getErrorCode());

        $this->expectException(ProductExportException::class);

        throw $exception;
    }

    public function testRenderFooterException(): void
    {
        $exception = ProductExportException::renderFooterException('Footer!');
        static::assertSame('Failed rendering string template using Twig: Footer!', $exception->getMessage());

        $this->expectException(ProductExportException::class);

        throw $exception;
    }

    public function testRenderFooterException660(): void
    {
        $exception = ProductExportException::renderFooterException('Footer!');
        static::assertSame('Failed rendering string template using Twig: Footer!', $exception->getMessage());

        $this->expectException(ProductExportException::class);

        throw $exception;
    }

    public function testRenderHeaderException660(): void
    {
        $exception = ProductExportException::renderHeaderException('Header!');
        static::assertSame('Failed rendering string template using Twig: Header!', $exception->getMessage());

        $this->expectException(ProductExportException::class);

        throw $exception;
    }

    public function testRenderProductException660(): void
    {
        $exception = ProductExportException::renderProductException('Product!');
        static::assertSame('Failed rendering string template using Twig: Product!', $exception->getMessage());

        $this->expectException(ProductExportException::class);

        throw $exception;
    }

    public function testProductExportNotFound(): void
    {
        $exception = ProductExportException::productExportNotFound('product-id');

        static::assertSame(Response::HTTP_NOT_FOUND, $exception->getStatusCode());
        static::assertSame(ProductExportException::PRODUCT_EXPORT_NOT_FOUND, $exception->getErrorCode());
        static::assertSame('Could not find products for export with id "product-id"', $exception->getMessage());

        $exception = ProductExportException::productExportNotFound();
        static::assertSame('No products for export found', $exception->getMessage());
    }

    public function testSalesChannelNotAllowed(): void
    {
        $exception = ProductExportException::salesChannelNotAllowed();

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ProductExportException::SALES_CHANNEL_NOT_ALLOWED_EXCEPTION, $exception->getErrorCode());
        static::assertSame('Only sales channels from type "Storefront" or "Headless" can be used for exports.', $exception->getMessage());
    }

    public function testSalesChannelNotFound(): void
    {
        $exception = ProductExportException::salesChannelNotFound();

        static::assertInstanceOf(SalesChannelNotFoundException::class, $exception);
        static::assertSame(Response::HTTP_PRECONDITION_FAILED, $exception->getStatusCode());
        static::assertSame('FRAMEWORK__ROUTING_SALES_CHANNEL_NOT_FOUND', $exception->getErrorCode());
        static::assertSame('No matching sales channel found.', $exception->getMessage());
    }

    public function testSalesChannelDomainNotFound(): void
    {
        $exception = ProductExportException::salesChannelDomainNotFound('export-id');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ProductExportException::SALES_CHANNEL_DOMAIN_NOT_FOUND_EXCEPTION, $exception->getErrorCode());
        static::assertSame('No sales channel domain found for product export with id export-id', $exception->getMessage());
        static::assertSame('export-id', $exception->getParameter('productExportId'));
    }

    public function testMalformedJsonlLine(): void
    {
        $exception = ProductExportException::malformedJsonlLine('Syntax error', 3);

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ProductExportException::JSONL_MALFORMED_LINE_EXCEPTION, $exception->getErrorCode());
        static::assertSame('Syntax error', $exception->getMessage());
        static::assertSame(['line' => 3], $exception->getParameters());
    }

    public function testJsonlLineMustDecodeToObject(): void
    {
        $exception = ProductExportException::jsonlLineMustDecodeToObject(7);

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ProductExportException::JSONL_LINE_NOT_OBJECT_EXCEPTION, $exception->getErrorCode());
        static::assertSame('Each JSONL line must decode to an object.', $exception->getMessage());
        static::assertSame(['line' => 7], $exception->getParameters());
    }

    public function testIncompleteFeed(): void
    {
        $exception = ProductExportException::incompleteFeed('feed.xml');

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
        static::assertSame('PRODUCT_EXPORT__INCOMPLETE_FEED', $exception->getErrorCode());
        static::assertSame('The feed "feed.xml" of the product export is incomplete and was not published.', $exception->getMessage());
    }
}
