<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class TaxException extends HttpException
{
    final public const DATASET_NOT_FOUND = 'DEVOPS_TAX__DEFAULT_TAX_RATES_DATASET_NOT_FOUND';
    final public const BASE_UNREADABLE = 'DEVOPS_TAX__BASE_UNREADABLE';
    final public const DATASET_INVALID = 'DEVOPS_TAX__DEFAULT_TAX_RATES_DATASET_INVALID';
    final public const PUBLISHED_RATES_UNUSABLE = 'DEVOPS_TAX__PUBLISHED_RATES_UNUSABLE';

    public static function datasetNotFound(string $path): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DATASET_NOT_FOUND,
            'The default tax rates dataset "{{ path }}" does not exist.',
            ['path' => $path]
        );
    }

    public static function datasetInvalid(string $reason): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DATASET_INVALID,
            'The default tax rates dataset is invalid: {{ reason }}',
            ['reason' => $reason]
        );
    }

    public static function baseUnreadable(string $base, string $reason): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::BASE_UNREADABLE,
            'The base "{{ base }}" cannot be read with git: {{ reason }}',
            ['base' => $base, 'reason' => $reason]
        );
    }

    public static function publishedRatesUnusable(string $source, string $reason): self
    {
        return new self(
            Response::HTTP_BAD_GATEWAY,
            self::PUBLISHED_RATES_UNUSABLE,
            'The rates published by {{ source }} cannot be used: {{ reason }}',
            ['source' => $source, 'reason' => $reason]
        );
    }
}
