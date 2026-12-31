<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Exception;

use Shopware\Core\Framework\Deprecation\BCChange\NewOptionalParameter;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('framework')]
class MappingEntityClassesException extends HttpException
{
    public const ERROR_CODE = 'FRAMEWORK__MAPPING_ENTITY_DEFINITION_CLASSES';

    #[NewOptionalParameter(version: 'v6.8.0', parameterName: 'entityName', parameterType: '?string', defaultValue: null, description: 'Name of the mapping entity. With a name, the message names the entity and the error carries it in its parameters.')]
    public function __construct(/* ?string $entityName = null */)
    {
        /** @deprecated tag:v6.8.0 - Remove next line as $entityName will become a part of method signature */
        /** @var string|null $entityName */
        $entityName = \func_get_args()[0] ?? null;

        if ($entityName === null) {
            parent::__construct(
                Response::HTTP_BAD_REQUEST,
                self::ERROR_CODE,
                'Mapping definition neither have entities nor collection.'
            );

            return;
        }

        parent::__construct(
            Response::HTTP_BAD_REQUEST,
            self::ERROR_CODE,
            'Entity "{{ entity }}" is a mapping entity and has no entities of its own. Read it through the many-to-many association of the entity it links, or write to it with a sync operation.',
            ['entity' => $entityName]
        );
    }
}
