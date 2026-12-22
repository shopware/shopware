<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Exception;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('framework')]
class MappingEntityClassesException extends HttpException
{
    public const ERROR_CODE = 'FRAMEWORK__MAPPING_ENTITY_DEFINITION_CLASSES';

    public function __construct()
    {
        parent::__construct(
            Response::HTTP_BAD_REQUEST,
            self::ERROR_CODE,
            'Mapping definition neither have entities nor collection.'
        );
    }

    public static function forEntity(string $entityName): self
    {
        $exception = new self();
        $exception->message = \sprintf(
            'Entity "%s" is a mapping entity and has no entities of its own. Read it through the many-to-many association of the entity it links, or write to it with a sync operation.',
            $entityName
        );

        return $exception;
    }
}
