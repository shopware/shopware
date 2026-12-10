<?php

declare(strict_types=1);

namespace Shopware\Core\Framework\Struct;

use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeNarrowing;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;

#[Package('framework')]
class StructException extends HttpException
{
    private const NORMALIZE_ERROR = 'FRAMEWORK__STRUCT__NORMALIZE_ERROR';

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function normalizeError(string $message): self|InvalidArgumentException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new InvalidArgumentException($message);
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::NORMALIZE_ERROR,
            $message,
        );
    }
}
