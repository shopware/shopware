<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms;

use Shopware\Core\Content\Cms\Exception\DuplicateCriteriaKeyException;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('discovery')]
class CmsException extends HttpException
{
    final public const DELETION_OF_DEFAULT_CODE = 'CONTENT__DELETION_DEFAULT_CMS_PAGE';
    final public const OVERALL_DEFAULT_SYSTEM_CONFIG_DELETION_CODE = 'CONTENT__DELETION_OVERALL_DEFAULT_CMS_PAGE';
    final public const INVALID_FIELD_CONFIG_SOURCE_CODE = 'CONTENT__INVALID_FIELD_CONFIG_SOURCE';
    final public const CMS_PAGE_NOT_FOUND = 'CONTENT__CMS_PAGE_NOT_FOUND';
    final public const UNEXPECTED_VALUE_TYPE = 'CONTENT__CMS_UNEXPECTED_VALUE_TYPE';
    final public const PAGE_CREATION_FAILURE = 'CONTENT__CMS_PAGE_CREATION_FAILURE';
    final public const MIGRATION_INVALID_MAPPING = 'CONTENT__CMS_PAGE_MIGRATION_INVALID_MAPPING';
    final public const MIGRATION_ELEMENT_NOT_MAPPED = 'CONTENT__CMS_PAGE_MIGRATION_ELEMENT_NOT_MAPPED';

    /**
     * @param array<string> $cmsPages
     */
    public static function deletionOfDefault(array $cmsPages): self
    {
        $pages = implode(', ', $cmsPages);

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::DELETION_OF_DEFAULT_CODE,
            'The cms pages with ids "{{ pages }}" are assigned as a default and therefore can not be deleted.',
            ['pages' => $pages]
        );
    }

    public static function overallDefaultSystemConfigDeletion(string $cmsPageId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::OVERALL_DEFAULT_SYSTEM_CONFIG_DELETION_CODE,
            'The cms page with id "{{ cmsPageId }}" is assigned as a default to all sales channels and therefore can not be deleted.',
            ['cmsPageId' => $cmsPageId]
        );
    }

    public static function invalidFieldConfigSource(string $name): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_FIELD_CONFIG_SOURCE_CODE,
            'The source of the provided field config "{{ name }}" is invalid. It should be from type string.',
            ['name' => $name]
        );
    }

    public static function duplicateCriteriaKey(string $key): self
    {
        return new DuplicateCriteriaKeyException($key);
    }

    public static function pageNotFound(string $pageId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::CMS_PAGE_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'page', 'field' => 'ID', 'value' => $pageId]
        );
    }

    public static function unexpectedFieldConfigValueType(
        string $fieldConfigName,
        string $expectedType,
        string $givenType
    ): self {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::UNEXPECTED_VALUE_TYPE,
            'Expected to load value of "{{ fieldConfigName }}" with type "{{ expectedType }}", but value with type "{{ givenType }}" given.',
            [
                'fieldConfigName' => $fieldConfigName,
                'expectedType' => $expectedType,
                'givenType' => $givenType,
            ]
        );
    }

    public static function pageCreationFailure(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PAGE_CREATION_FAILURE,
            $message,
        );
    }

    public static function migrationElementNotMapped(string $elementType): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MIGRATION_ELEMENT_NOT_MAPPED,
            'The CMS page cannot be migrated: there is no migration mapping for its element type "{{ elementType }}".',
            ['elementType' => $elementType],
        );
    }

    public static function migrationInvalidMapping(string $origin, string $path, string $reason): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MIGRATION_INVALID_MAPPING,
            'Invalid CMS migration mapping {{ origin }} at "{{ path }}": {{ reason }}',
            ['origin' => $origin, 'path' => $path, 'reason' => $reason],
        );
    }
}
