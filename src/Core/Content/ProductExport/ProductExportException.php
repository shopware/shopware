<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\Exception\SalesChannelNotFoundException;
use Shopware\Core\Framework\ShopwareHttpException;
use Symfony\Component\HttpFoundation\Response;

#[Package('inventory')]
class ProductExportException extends HttpException
{
    public const TEMPLATE_BODY_NOT_SET = 'PRODUCT_EXPORT__TEMPLATE_BODY_NOT_SET';

    public const RENDER_FOOTER_EXCEPTION = 'PRODUCT_EXPORT__RENDER_FOOTER_EXCEPTION';

    public const RENDER_HEADER_EXCEPTION = 'PRODUCT_EXPORT__RENDER_HEADER_EXCEPTION';

    public const RENDER_PRODUCT_EXCEPTION = 'PRODUCT_EXPORT__RENDER_PRODUCT_EXCEPTION';

    public const PRODUCT_EXPORT_NOT_FOUND = 'CONTENT__PRODUCT_EXPORT_EMPTY';
    public const SALES_CHANNEL_NOT_ALLOWED_EXCEPTION = 'PRODUCT_EXPORT_SALES_CHANNEL_NOT_ALLOWED_EXCEPTION';

    public const SALES_CHANNEL_DOMAIN_NOT_FOUND_EXCEPTION = 'PRODUCT_EXPORT__SALES_CHANNEL_DOMAIN_NOT_FOUND_EXCEPTION';
    public const TEMPLATE_FILE_NOT_FOUND_EXCEPTION = 'PRODUCT_EXPORT__TEMPLATE_FILE_NOT_FOUND_EXCEPTION';
    public const TEMPLATE_FILE_NOT_LOADABLE_EXCEPTION = 'PRODUCT_EXPORT__TEMPLATE_FILE_NOT_LOADABLE_EXCEPTION';
    public const JSONL_MALFORMED_LINE_EXCEPTION = 'PRODUCT_EXPORT__JSONL_MALFORMED_LINE_EXCEPTION';
    public const JSONL_LINE_NOT_OBJECT_EXCEPTION = 'PRODUCT_EXPORT__JSONL_LINE_NOT_OBJECT_EXCEPTION';
    public const GENERATED_BY_SCHEDULER_EXCEPTION = 'PRODUCT_EXPORT__GENERATED_BY_SCHEDULER';
    public const INCOMPLETE_FEED_EXCEPTION = 'PRODUCT_EXPORT__INCOMPLETE_FEED';

    public static function templateBodyNotSet(): ProductExportException
    {
        return new self(Response::HTTP_BAD_REQUEST, self::TEMPLATE_BODY_NOT_SET, 'Template body not set');
    }

    public static function renderFooterException(string $message): ShopwareHttpException
    {
        return new self(Response::HTTP_BAD_REQUEST, self::RENDER_FOOTER_EXCEPTION, self::getErrorMessage($message));
    }

    public static function renderHeaderException(string $message): ShopwareHttpException
    {
        return new self(Response::HTTP_BAD_REQUEST, self::RENDER_HEADER_EXCEPTION, self::getErrorMessage($message));
    }

    public static function renderProductException(string $message): ShopwareHttpException
    {
        return new self(Response::HTTP_BAD_REQUEST, self::RENDER_PRODUCT_EXCEPTION, self::getErrorMessage($message));
    }

    public static function productExportNotFound(?string $id = null): self
    {
        if ($id) {
            return new self(
                Response::HTTP_NOT_FOUND,
                self::PRODUCT_EXPORT_NOT_FOUND,
                self::$couldNotFindMessage,
                ['entity' => 'products for export', 'field' => 'id', 'value' => $id],
            );
        }

        return new self(
            Response::HTTP_NOT_FOUND,
            self::PRODUCT_EXPORT_NOT_FOUND,
            'No products for export found'
        );
    }

    public static function salesChannelNotAllowed(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::SALES_CHANNEL_NOT_ALLOWED_EXCEPTION,
            'Only sales channels from type "Storefront" or "Headless" can be used for exports.'
        );
    }

    public static function salesChannelNotFound(): ShopwareHttpException
    {
        return new SalesChannelNotFoundException();
    }

    public static function salesChannelDomainNotFound(string $productExportId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::SALES_CHANNEL_DOMAIN_NOT_FOUND_EXCEPTION,
            'No sales channel domain found for product export with id {{ productExportId }}',
            ['productExportId' => $productExportId]
        );
    }

    public static function templateFileNotFound(string $template): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::TEMPLATE_FILE_NOT_FOUND_EXCEPTION,
            'Product export template "{{ template }}" could not be found.',
            ['template' => $template]
        );
    }

    public static function templateFileNotLoadable(string $template): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::TEMPLATE_FILE_NOT_LOADABLE_EXCEPTION,
            'Product export template "{{ template }}" could not be loaded.',
            ['template' => $template]
        );
    }

    public static function malformedJsonlLine(string $message, int $line): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::JSONL_MALFORMED_LINE_EXCEPTION,
            $message,
            ['line' => $line]
        );
    }

    public static function jsonlLineMustDecodeToObject(int $line): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::JSONL_LINE_NOT_OBJECT_EXCEPTION,
            'Each JSONL line must decode to an object.',
            ['line' => $line]
        );
    }

    public static function generatedByScheduler(string $productExportId, string $fileName): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::GENERATED_BY_SCHEDULER_EXCEPTION,
            'The product export "{{ fileName }}" ({{ productExportId }}) is configured to be generated by the scheduler and is therefore not generated by this command. Use the "--force" option to generate it anyway.',
            ['productExportId' => $productExportId, 'fileName' => $fileName]
        );
    }

    public static function incompleteFeed(string $fileName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INCOMPLETE_FEED_EXCEPTION,
            'The feed "{{ fileName }}" of the product export is incomplete and was not published.',
            ['fileName' => $fileName]
        );
    }

    private static function getErrorMessage(string $message): string
    {
        return \sprintf('Failed rendering string template using Twig: %s', $message);
    }
}
