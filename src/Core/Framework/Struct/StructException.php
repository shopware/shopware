<?php

declare(strict_types=1);

namespace Shopware\Core\Framework\Struct;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Exception\AssignException;
use Symfony\Component\HttpFoundation\Response;

#[Package('framework')]
class StructException extends HttpException
{
    private const ASSIGN_TYPE_ERROR = 'FRAMEWORK__STRUCT__ASSIGN_TYPE_ERROR';

    public static function assignTypeError(\TypeError $error): self
    {
        return new AssignException(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ASSIGN_TYPE_ERROR,
            $error->getMessage(),
            ['typeError' => $error],
            $error,
        );
    }
}
