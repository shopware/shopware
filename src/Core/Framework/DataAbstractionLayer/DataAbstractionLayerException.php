<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer;

use Shopware\Core\Framework\Api\Exception\InvalidSyncOperationException;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\FieldAccessorBuilderNotFoundException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\InvalidSortingDirectionException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\ParentAssociationCanNotBeFetched;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Exception\UnmappedFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Projection;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\ApiProtectionException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\DefinitionNotFoundException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\EntityRepositoryNotFoundException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\ImpossibleWriteOrderException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidAggregationQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidEntityUuidException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidFilterQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidPriceFieldTypeException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidRangeFilterParamException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidSortQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\MissingSystemTranslationException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\MissingTranslationLanguageException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\PropertyNotFoundException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\RuntimeFieldInCriteriaException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\UnableToLoadPathException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\UnsupportedCommandTypeException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteTypeIntendException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\FieldException\ExpectedArrayException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolation;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolationException;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeNarrowing;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Script\Execution\Hook;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Elasticsearch\Product\ElasticsearchProductException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\ValidatorException;

#[Package('framework')]
class DataAbstractionLayerException extends HttpException
{
    public const INVALID_FIELD_SERIALIZER_CODE = 'FRAMEWORK__INVALID_FIELD_SERIALIZER';
    public const INVALID_PROJECTION = 'FRAMEWORK__INVALID_PROJECTION';
    public const INVALID_CRON_INTERVAL_CODE = 'FRAMEWORK__INVALID_CRON_INTERVAL_FORMAT';
    public const INVALID_DATE_INTERVAL_CODE = 'FRAMEWORK__INVALID_DATE_INTERVAL_FORMAT';
    public const INVALID_CRITERIA_IDS = 'FRAMEWORK__INVALID_CRITERIA_IDS';
    public const INVALID_API_CRITERIA_IDS = 'FRAMEWORK__INVALID_API_CRITERIA_IDS';
    public const CANNOT_CREATE_NEW_VERSION = 'FRAMEWORK__CANNOT_CREATE_NEW_VERSION';
    public const CLONE_PROTECTED = 'FRAMEWORK__CLONE_PROTECTED';
    public const VERSION_MERGE_ALREADY_LOCKED = 'FRAMEWORK__VERSION_MERGE_ALREADY_LOCKED';
    public const VERSION_MERGE_SAME_VERSION = 'FRAMEWORK__VERSION_MERGE_SAME_VERSION';
    public const INVALID_LANGUAGE_ID = 'FRAMEWORK__INVALID_LANGUAGE_ID';
    public const VERSION_NO_COMMITS_FOUND = 'FRAMEWORK__VERSION_NO_COMMITS_FOUND';
    public const VERSION_NOT_EXISTS = 'FRAMEWORK__VERSION_NOT_EXISTS';
    public const ENTITY_NOT_VERSION_AWARE = 'FRAMEWORK__ENTITY_NOT_VERSION_AWARE';
    public const MIGRATION_STUB_NOT_FOUND = 'FRAMEWORK__MIGRATION_STUB_NOT_FOUND';
    public const DAL_MIGRATION_PLUGIN_NOT_UNIQUE = 'FRAMEWORK__DAL_MIGRATION_PLUGIN_NOT_UNIQUE';
    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public const MIGRATION_DIRECTORY_NOT_FOUND = 'FRAMEWORK__MIGRATION_DIRECTORY_NOT_FOUND';
    public const FIELD_TYPE_NOT_FOUND = 'FRAMEWORK__FIELD_TYPE_NOT_FOUND';
    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public const PLUGIN_NOT_FOUND = 'FRAMEWORK__PLUGIN_NOT_FOUND';
    public const INVALID_FILTER_QUERY = 'FRAMEWORK__INVALID_FILTER_QUERY';
    public const INVALID_GROUPING_QUERY = 'FRAMEWORK__INVALID_GROUPING_QUERY';
    public const INVALID_RANGE_FILTER_PARAMS = 'FRAMEWORK__INVALID_RANGE_FILTER_PARAMS';
    public const INVALID_SORT_QUERY = 'FRAMEWORK__INVALID_SORT_QUERY';
    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public const UNABLE_TO_FETCH_FOREIGN_KEY = 'FRAMEWORK__UNABLE_TO_FETCH_FOREIGN_KEY';
    public const REFERENCE_FIELD_BY_STORAGE_NAME_NOT_FOUND = 'FRAMEWORK__REFERENCE_FIELD_BY_STORAGE_NAME_NOT_FOUND';
    public const INCONSISTENT_PRIMARY_KEY = 'FRAMEWORK__INCONSISTENT_PRIMARY_KEY';
    public const VERSION_FIELD_NOT_FOUND = 'FRAMEWORK__VERSION_FIELD_NOT_FOUND';
    public const FIELD_NOT_FOUND = 'FRAMEWORK__FIELD_NOT_FOUND';
    public const FIELD_BY_STORAGE_NAME_NOT_FOUND = 'FRAMEWORK__FIELD_BY_STORAGE_NAME_NOT_FOUND';
    public const MISSING_PARENT_FOREIGN_KEY = 'FRAMEWORK__MISSING_PARENT_FOREIGN_KEY';
    public const INVALID_WRITE_INPUT = 'FRAMEWORK__INVALID_WRITE_INPUT';
    public const DECODE_HANDLED_BY_HYDRATOR = 'FRAMEWORK__DECODE_HANDLED_BY_HYDRATOR';
    public const ATTRIBUTE_NOT_FOUND = 'FRAMEWORK__ATTRIBUTE_NOT_FOUND';
    public const EXPECTED_ARRAY_WITH_TYPE = 'FRAMEWORK__EXPECTED_ARRAY_WITH_TYPE';
    public const EXPECTED_FIELD_VALUE_TYPE_WITH_VALUE = 'FRAMEWORK__EXPECTED_FIELD_VALUE_TYPE_WITH_VALUE';
    public const REPOSITORY_ITERATOR_EXPECTED_STRING_LAST_ID = 'FRAMEWORK__REPOSITORY_ITERATOR_EXPECTED_STRING_LAST_ID';
    public const REPOSITORY_ITERATOR_MISSING_AUTO_INCREMENT = 'FRAMEWORK__REPOSITORY_ITERATOR_MISSING_AUTO_INCREMENT';
    public const INVALID_AGGREGATION_NAME = 'FRAMEWORK__INVALID_AGGREGATION_NAME';
    public const MISSING_FIELD_VALUE = 'FRAMEWORK__MISSING_FIELD_VALUE';
    public const NOT_CUSTOM_FIELDS_SUPPORT = 'FRAMEWORK__NOT_CUSTOM_FIELDS_SUPPORT';
    public const INTERNAL_FIELD_ACCESS_NOT_ALLOWED = 'FRAMEWORK__INTERNAL_FIELD_ACCESS_NOT_ALLOWED';
    public const PROPERTY_NOT_FOUND = 'FRAMEWORK__PROPERTY_NOT_FOUND';
    public const NOT_AN_INSTANCE_OF_ENTITY_COLLECTION = 'FRAMEWORK__NOT_AN_INSTANCE_OF_ENTITY_COLLECTION';
    public const REFERENCE_FIELD_NOT_FOUND = 'FRAMEWORK__REFERENCE_FIELD_NOT_FOUND';
    public const NO_ID_FOR_ASSOCIATION = 'FRAMEWORK__NO_ID_FOR_ASSOCIATION';
    public const MISSING_ASSOCIATION = 'FRAMEWORK__MISSING_ASSOCIATION';
    public const NO_INVERSE_ASSOCIATION_FOUND = 'FRAMEWORK__NO_INVERSE_ASSOCIATION_FOUND';
    public const NOT_SUPPORTED_FIELD_FOR_AGGREGATION = 'FRAMEWORK__NOT_SUPPORTED_FIELD_FOR_AGGREGATION';
    public const INVALID_DATE_FORMAT = 'FRAMEWORK__INVALID_DATE_FORMAT';
    public const INVALID_DATE_HISTOGRAM_INTERVAL = 'FRAMEWORK__INVALID_DATE_HISTOGRAM_INTERVAL';
    public const INVALID_TIMEZONE = 'FRAMEWORK__INVALID_TIMEZONE';
    public const INVALID_ENUM_FIELD = 'FRAMEWORK__INVALID_ENUM_FIELD';
    public const CANNOT_FIND_PARENT_STORAGE_FIELD = 'FRAMEWORK__CAN_NOT_FIND_PARENT_STORAGE_FIELD';
    public const INVALID_PARENT_ASSOCIATION_EXCEPTION = 'FRAMEWORK__INVALID_PARENT_ASSOCIATION_EXCEPTION';
    public const PARENT_FIELD_KEY_CONSTRAINT_MISSING = 'FRAMEWORK__PARENT_FIELD_KEY_CONSTRAINT_MISSING';
    public const PARENT_FIELD_NOT_FOUND_EXCEPTION = 'FRAMEWORK__PARENT_FIELD_NOT_FOUND_EXCEPTION';
    public const PRIMARY_KEY_NOT_PROVIDED = 'FRAMEWORK__PRIMARY_KEY_NOT_PROVIDED';
    public const NO_GENERATOR_FOR_FIELD_TYPE = 'FRAMEWORK__NO_GENERATOR_FOR_FIELD_TYPE';
    public const FOREIGN_KEY_NOT_FOUND_IN_DEFINITION = 'FRAMEWORK__FOREIGN_KEY_NOT_FOUND_IN_DEFINITION';
    public const ATOMIC_TRANSACTION_FAILED = 'FRAMEWORK__ATOMIC_TRANSACTION_FAILED';
    public const INVALID_CHUNK_SIZE = 'FRAMEWORK__INVALID_CHUNK_SIZE';
    public const HOOK_INJECTION_EXCEPTION = 'FRAMEWORK__HOOK_INJECTION_EXCEPTION';
    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public const FRAMEWORK_DEPRECATED_DEFINITION_CALL = 'FRAMEWORK__DEPRECATED_DEFINITION_CALL';
    public const UNSUPPORTED_QUERY_FILTER = 'FRAMEWORK__UNSUPPORTED_QUERY_FILTER';
    public const INVALID_SORT_DIRECTION = 'FRAMEWORK__INVALID_SORT_DIRECTION';
    public const PRODUCT_SEARCH_CONFIGURATION_NOT_FOUND = 'FRAMEWORK__PRODUCT_SEARCH_CONFIGURATION_NOT_FOUND';
    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public const ENTITY_NOT_VERSIONABLE = 'FRAMEWORK__DAL_ENTITY_NOT_VERSIONABLE';
    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public const INVALID_UUID = 'FRAMEWORK__DAL_INVALID_UUID';
    public const INVALID_COMPRESSED_CRITERIA_PARAMETER = 'FRAMEWORK__INVALID_COMPRESSED_CRITERIA_PARAMETER';
    public const DBAL_UNMAPPED_FIELD = 'FRAMEWORK__DBAL_UNMAPPED_FIELD';
    public const DBAL_UNEXPECTED_FIELD_TYPE = 'FRAMEWORK__DBAL_UNEXPECTED_FIELD_TYPE';
    public const DBAL_INVALID_IDENTIFIER = 'FRAMEWORK__DBAL_INVALID_IDENTIFIER';
    public const DBAL_MISSING_VERSION_FIELD = 'FRAMEWORK__DBAL_MISSING_VERSION_FIELD';
    public const DBAL_NO_TRANSLATION_DEFINITION = 'FRAMEWORK__DBAL_NO_TRANSLATION_DEFINITION';
    public const DBAL_MISSING_TRANSLATED_STORAGE_AWARE_PROPERTY = 'FRAMEWORK__DBAL_MISSING_TRANSLATED_STORAGE_AWARE_PROPERTY';
    public const DBAL_PRIMARY_KEY_NOT_STORAGE_AWARE = 'FRAMEWORK__DBAL_PRIMARY_KEY_NOT_STORAGE_AWARE';
    public const DBAL_ONLY_STORAGE_AWARE_FIELDS_IN_READ_CONDITION = 'FRAMEWORK__DBAL_ONLY_STORAGE_AWARE_FIELDS_IN_READ_CONDITION';
    public const DBAL_ONLY_STORAGE_AWARE_FIELDS_AS_TRANSLATED = 'FRAMEWORK__DBAL_ONLY_STORAGE_AWARE_FIELDS_AS_TRANSLATED';
    public const DBAL_FIELD_ACCESSOR_BUILDER_NOT_FOUND = 'FRAMEWORK__DBAL_FIELD_ACCESSOR_BUILDER_NOT_FOUND';
    public const DBAL_CANNOT_BUILD_ACCESSOR = 'FRAMEWORK__DBAL_CANNOT_BUILD_ACCESSOR';
    public const DBAL_UNEXPECTED_ASSOCIATION_FIELD_CLASS = 'FRAMEWORK__DBAL_UNEXPECTED_ASSOCIATION_FIELD_CLASS';
    public const DBAL_EXPECTED_ASSOCIATION_FIELD_IN_FIRST_LEVEL_OF_JOIN_GROUP = 'FRAMEWORK__DBAL_EXPECTED_ASSOCIATION_FIELD_IN_FIRST_LEVEL_OF_JOIN_GROUP';
    public const ENTITY_INDEXER_NOT_FOUND = 'FRAMEWORK__ENTITY_INDEXER_NOT_FOUND';
    public const INVALID_SYNC_OPERATION_EXCEPTION = 'FRAMEWORK__DAL_INVALID_SYNC_OPERATION';
    public const FOREIGN_KEY_HAS_NO_ASSOCIATION_FIELD = 'FRAMEWORK__FOREIGN_KEY_HAS_NO_ASSOCIATION_FIELD';
    public const WRONG_FIELD_TYPE_FOR_EXTENSION = 'FRAMEWORK__WRONG_FIELD_TYPE_FOR_EXTENSION';
    public const DBAL_SERIALIZED_FIELD_REQUIRES_INDEXER = 'FRAMEWORK__DBAL_SERIALIZED_FIELD_REQUIRES_INDEXER';
    public const INVALID_WRITE_CONTEXT = 'FRAMEWORK__DAL_INVALID_WRITE_CONTEXT';
    public const TREE_UPDATER_ERROR = 'FRAMEWORK__DAL_TREE_UPDATER_ERROR';
    public const ASSOCIATION_NOT_INHERITED = 'FRAMEWORK__DAL_ASSOCIATION_NOT_INHERITED';
    public const ENTITY_HYDRATOR_ERROR = 'FRAMEWORK__DAL_ENTITY_HYDRATOR_ERROR';
    public const TRANSLATION_DEFINITION_PARENT_MISSING = 'FRAMEWORK__DAL_TRANSLATION_DEFINITION_PARENT_MISSING';
    public const TRANSLATION_DEFINITION_PARENT_CLASS_NOT_IMPLEMENTED = 'FRAMEWORK__DAL_TRANSLATION_DEFINITION_PARENT_CLASS_NOT_IMPLEMENTED';
    public const UNABLE_TO_LOAD_PATH = 'FRAMEWORK__DAL_UNABLE_TO_LOAD_PATH';

    public const CRITERIA_FIELDS_AND_EXCLUDED_FIELDS_MUTUALLY_EXCLUSIVE = 'FRAMEWORK__DAL_CRITERIA_FIELDS_AND_EXCLUDED_FIELDS_MUTUALLY_EXCLUSIVE';
    public const FIELD_CANNOT_BE_EXCLUDED = 'FRAMEWORK__DAL_FIELD_CANNOT_BE_EXCLUDED';
    public const CANNOT_EXCLUDE_UNKNOWN_FIELD = 'FRAMEWORK__DAL_CANNOT_EXCLUDE_UNKNOWN_FIELD';

    public const OUTCOME_ROW_COLUMN_NOT_REQUESTED = 'FRAMEWORK__DAL_OUTCOME_ROW_COLUMN_NOT_REQUESTED';
    public const WRITE_OUTCOME_WITHOUT_COLUMNS = 'FRAMEWORK__DAL_WRITE_OUTCOME_WITHOUT_COLUMNS';

    public static function writeOutcomeWithoutColumns(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::WRITE_OUTCOME_WITHOUT_COLUMNS,
            'WriteOutcome needs the columns to read.',
        );
    }

    public static function outcomeRowColumnNotRequested(string $column): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::OUTCOME_ROW_COLUMN_NOT_REQUESTED,
            'Column "{{ column }}" was not requested. Pass it to WriteOutcome with the other columns.',
            ['column' => $column],
        );
    }

    public static function criteriaFieldsAndExcludedFieldsAreMutuallyExclusive(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CRITERIA_FIELDS_AND_EXCLUDED_FIELDS_MUTUALLY_EXCLUSIVE,
            'Criteria::addFields() (allowlist) and Criteria::excludeFields() (denylist) cannot be combined on the same criteria.',
        );
    }

    public static function fieldCannotBeExcluded(string $field, string $entity, string $reason): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::FIELD_CANNOT_BE_EXCLUDED,
            'Field "{{ field }}" of entity "{{ entity }}" cannot be excluded because {{ reason }}.',
            ['field' => $field, 'entity' => $entity, 'reason' => $reason],
        );
    }

    public static function cannotExcludeUnknownField(string $field, string $entity): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CANNOT_EXCLUDE_UNKNOWN_FIELD,
            'Field "{{ field }}" cannot be excluded: it is not a top-level field of entity "{{ entity }}".',
            ['field' => $field, 'entity' => $entity],
        );
    }

    public static function invalidSerializerField(string $expectedClass, Field $field): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_FIELD_SERIALIZER_CODE,
            'Expected field of type "{{ expectedField }}" got "{{ field }}".',
            ['expectedField' => $expectedClass, 'field' => $field::class]
        );
    }

    public static function invalidProjection(string $serviceId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_PROJECTION,
            'Projection service "{{ serviceId }}" must implement the "{{ interface }}" interface and be tagged with "shopware.dal.projection".',
            ['serviceId' => $serviceId, 'interface' => Projection::class],
        );
    }

    public static function invalidCronIntervalFormat(string $cronIntervalString): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_CRON_INTERVAL_CODE,
            'Unknown or bad CronInterval format "{{ cronIntervalString }}".',
            ['cronIntervalString' => $cronIntervalString],
        );
    }

    public static function writeTypeIntendError(
        EntityDefinition $definition,
        string $expectedClass,
        string $actualClass
    ): self {
        return new WriteTypeIntendException(
            $definition,
            $expectedClass,
            $actualClass
        );
    }

    /**
     * Like writeTypeIntendError(), but names the record whose write command does not match.
     *
     * @param string $path the path of the record in the written payload, e.g. "/0/children/1"
     * @param array<string, string> $primaryKey the primary key of the record by property name, ids as hex, versions excluded
     */
    public static function writeTypeIntendErrorForRecord(
        EntityDefinition $definition,
        string $expectedClass,
        string $actualClass,
        string $path,
        array $primaryKey
    ): WriteTypeIntendException {
        return new WriteTypeIntendException(
            $definition,
            $expectedClass,
            $actualClass,
            $path,
            $primaryKey
        );
    }

    /**
     * @param list<string> $remainingEntities
     */
    public static function impossibleWriteOrder(array $remainingEntities): self
    {
        return new ImpossibleWriteOrderException($remainingEntities);
    }

    public static function invalidDateIntervalFormat(
        string $dateIntervalString,
        ?\Throwable $previous = null,
    ): self {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_DATE_INTERVAL_CODE,
            'Unknown or bad DateInterval format "{{ dateIntervalString }}".',
            ['dateIntervalString' => $dateIntervalString],
            $previous,
        );
    }

    /**
     * @param list<string> $allowedFormats
     */
    public static function invalidDateFormat(string $dateFormat, array $allowedFormats): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_DATE_FORMAT,
            'Provided date format "{{ dateFormat }}" is not supported. Supported formats: {{ allowedFormats }}.',
            ['dateFormat' => $dateFormat, 'allowedFormats' => implode(', ', $allowedFormats)]
        );
    }

    /**
     * @param array<mixed> $ids
     */
    public static function invalidCriteriaIds(array $ids, string $reason): self
    {
        return new InvalidCriteriaIdsException(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_CRITERIA_IDS,
            'Invalid ids provided in criteria. {{ reason }}. Ids: {{ ids }}.',
            ['ids' => print_r($ids, true), 'reason' => $reason]
        );
    }

    public static function repositoryIteratorExpectedStringLastId(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REPOSITORY_ITERATOR_EXPECTED_STRING_LAST_ID,
            'Expected string as last element of ids array.'
        );
    }

    public static function repositoryIteratorMissingAutoIncrement(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REPOSITORY_ITERATOR_MISSING_AUTO_INCREMENT,
            'Expected the id search result to contain the autoIncrement value of the last id.'
        );
    }

    public static function invalidApiCriteriaIds(self $previous): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_API_CRITERIA_IDS,
            $previous->getMessage(),
            $previous->getParameters(),
        );
    }

    public static function invalidLanguageId(?string $languageId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_LANGUAGE_ID,
            'The provided language id "{{ languageId }}" is invalid.',
            ['languageId' => $languageId]
        );
    }

    public static function invalidFilterQuery(string $message, string $path = ''): self
    {
        return new InvalidFilterQueryException(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_FILTER_QUERY,
            $message,
            ['path' => $path]
        );
    }

    public static function invalidGroupingQuery(string $message, string $path = ''): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_GROUPING_QUERY,
            $message,
            ['path' => $path]
        );
    }

    public static function invalidRangeFilterParams(string $message): self
    {
        return new InvalidRangeFilterParamException(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_RANGE_FILTER_PARAMS,
            $message,
        );
    }

    public static function invalidSortQuery(string $message, string $path = ''): InvalidSortQueryException
    {
        return new InvalidSortQueryException(
            $message,
            ['path' => $path]
        );
    }

    public static function cannotCreateNewVersion(string $entity, string $id): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CANNOT_CREATE_NEW_VERSION,
            'Cannot create new version. {{ entity }} by id {{ id }} not found.',
            ['entity' => $entity, 'id' => $id]
        );
    }

    public static function cloneProtected(string $entity, string $scope): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::CLONE_PROTECTED,
            'The entity "{{ entity }}" is clone protected for your scope "{{ scope }}".',
            [
                'entity' => $entity,
                'scope' => $scope,
            ],
        );
    }

    public static function versionMergeAlreadyLocked(string $versionId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::VERSION_MERGE_ALREADY_LOCKED,
            'Merging of version {{ versionId }} is locked, as the merge is already running by another process.',
            ['versionId' => $versionId]
        );
    }

    public static function versionMergeSameVersion(string $versionId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::VERSION_MERGE_SAME_VERSION,
            'Cannot merge version {{ versionId }} into itself.',
            ['versionId' => $versionId]
        );
    }

    public static function entityNotVersionAware(string $entityName): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::ENTITY_NOT_VERSION_AWARE,
            'Entity "{{ entityName }}" is not version aware',
            ['entityName' => $entityName]
        );
    }

    public static function noCommitsFound(string $versionId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::VERSION_NO_COMMITS_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'commits', 'field' => 'version', 'value' => $versionId]
        );
    }

    public static function versionNotExists(string $versionId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::VERSION_NOT_EXISTS,
            'Version {{ versionId }} does not exist. Version was probably deleted or already merged.',
            ['versionId' => $versionId]
        );
    }

    public static function migrationStubNotFound(string $path): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MIGRATION_STUB_NOT_FOUND,
            'Unable to load stub file from: {{ path }}.',
            ['path' => $path]
        );
    }

    /**
     * @param list<string> $matchingPluginNames
     */
    public static function migrationPluginNotUnique(string $pluginName, array $matchingPluginNames): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DAL_MIGRATION_PLUGIN_NOT_UNIQUE,
            'Expected exactly one plugin matching "{{ pluginName }}", but found {{ count }}: {{ plugins }}',
            [
                'pluginName' => $pluginName,
                'count' => \count($matchingPluginNames),
                'plugins' => implode(';', $matchingPluginNames),
            ],
        );
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public static function migrationDirectoryNotFound(string $path): self
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0'),
        );

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MIGRATION_DIRECTORY_NOT_FOUND,
            'Migration directory not found: {{ path }}.',
            ['path' => $path]
        );
    }

    public static function fieldHasNoType(string $fieldName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::FIELD_TYPE_NOT_FOUND,
            'Field {{ fieldName }} has no type',
            ['fieldName' => $fieldName]
        );
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public static function pluginNotFound(string $pluginName): self
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0'),
        );

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PLUGIN_NOT_FOUND,
            'Plugin {{ fieldName }} not be found',
            ['pluginName' => $pluginName]
        );
    }

    /**
     * @param array<string> $primaryKey
     *
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public static function unableToFetchForeignKey(string $entity, array $primaryKey): self
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0'),
        );

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::UNABLE_TO_FETCH_FOREIGN_KEY,
            'Unable to fetch foreign key for {{ entity }} with primary key {{ primaryKey }}',
            ['entity' => $entity, 'primaryKey' => implode(', ', $primaryKey)]
        );
    }

    public static function missingParentForeignKey(string $entity): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MISSING_PARENT_FOREIGN_KEY,
            'Can not detect foreign key for parent definition {{ entity }}',
            ['entity' => $entity]
        );
    }

    public static function fieldByStorageNameNotFound(string $entity, string $storageName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::FIELD_BY_STORAGE_NAME_NOT_FOUND,
            'Field by storage name {{ storageName }} not found in entity {{ entity }}',
            ['storageName' => $storageName, 'entity' => $entity]
        );
    }

    public static function inconsistentPrimaryKey(string $entity, string $primaryKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INCONSISTENT_PRIMARY_KEY,
            'Inconsistent primary key {{ primaryKey }} for entity {{ entity }}',
            ['primaryKey' => $primaryKey, 'entity' => $entity]
        );
    }

    public static function referenceFieldByStorageNameNotFound(string $entity, string $storageName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REFERENCE_FIELD_BY_STORAGE_NAME_NOT_FOUND,
            'Can not detect reference field with storage name {{ storageName }} in definition {{ entity }}',
            ['storageName' => $storageName, 'entity' => $entity]
        );
    }

    /**
     * @param class-string $definitionClass
     */
    public static function fkFieldByStorageNameNotFound(string $definitionClass, string $storageName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REFERENCE_FIELD_BY_STORAGE_NAME_NOT_FOUND,
            'Can not detect FK field with storage name {{ storageName }} in definition {{ definitionClass }}',
            ['storageName' => $storageName, 'definitionClass' => $definitionClass]
        );
    }

    /**
     * @param class-string $definitionClass
     */
    public static function languageFieldByStorageNameNotFound(string $definitionClass, string $storageName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REFERENCE_FIELD_BY_STORAGE_NAME_NOT_FOUND,
            'Can not detect language field with storage name {{ storageName }} in definition {{ definitionClass }}',
            ['storageName' => $storageName, 'definitionClass' => $definitionClass]
        );
    }

    public static function invalidWriteInput(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_WRITE_INPUT,
            $message,
        );
    }

    public static function expectedArray(string $path): self
    {
        return new ExpectedArrayException($path);
    }

    public static function expectedAssociativeArray(string $path): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_WRITE_INPUT,
            'Expected data at {{ path }} to be an associative array.',
            ['path' => $path]
        );
    }

    public static function decodeHandledByHydrator(Field $field): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::DECODE_HANDLED_BY_HYDRATOR,
            'Decoding of {{ fieldClass }} is handled by the entity hydrator.',
            ['fieldClass' => $field::class]
        );
    }

    /**
     * @param class-string $definitionClass
     */
    public static function definitionFieldDoesNotExist(string $definitionClass, string $field): self
    {
        return self::referenceFieldByStorageNameNotFound($definitionClass, $field);
    }

    public static function missingSystemTranslation(string $path): self
    {
        return new MissingSystemTranslationException($path);
    }

    public static function missingTranslation(string $path, int $index): self
    {
        return new MissingTranslationLanguageException($path, $index);
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public static function invalidUuid(string $uuid): self
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0'),
        );

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_UUID,
            'Invalid UUID provided: {{ uuid }}',
            ['uuid' => $uuid]
        );
    }

    public static function canNotFindAttribute(string $attribute, string $property): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ATTRIBUTE_NOT_FOUND,
            'Can not find attribute "{{ attribute }}" for property {{ property }}',
            ['attribute' => $attribute, 'property' => $property]
        );
    }

    public static function expectedArrayWithType(string $path, string $type): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::EXPECTED_ARRAY_WITH_TYPE,
            \sprintf('Expected data at %s to be of the type array, %s given', $path, $type),
            ['path' => $path, 'type' => $type]
        );
    }

    public static function expectedFieldValueOfTypeWithValue(
        Field $field,
        string $expectedType,
        string $actualValue
    ): self {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::EXPECTED_FIELD_VALUE_TYPE_WITH_VALUE,
            'Expected value of {{ fieldClass }} to be of type "{{ expectedType }}", got "{{ actualValue }}".',
            ['fieldClass' => $field::class, 'expectedType' => $expectedType, 'actualValue' => $actualValue]
        );
    }

    public static function invalidAggregationName(string $name): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_AGGREGATION_NAME,
            'Invalid aggregation name "{{ name }}". It must not contain a backtick, quote, question mark, colon, semicolon, backslash, SQL comment marker, or control character.',
            ['name' => $name]
        );
    }

    public static function invalidIdFieldType(Field $field, mixed $value): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_FIELD_SERIALIZER_CODE,
            \sprintf(
                'Expected ID field value to be of type "string", but got "%s" in field "%s".',
                \gettype($value),
                $field->getPropertyName()
            )
        );
    }

    public static function noGeneratorForFieldTypeFound(Field $field): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::NO_GENERATOR_FOR_FIELD_TYPE,
            \sprintf(
                'There is no generator for field type "%s".',
                $field::class,
            )
        );
    }

    public static function invalidArraySerialization(Field $field, mixed $value): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_WRITE_INPUT,
            \sprintf(
                'Expected a string but got an array or invalid type in field "%s". Value: "%s".',
                $field->getPropertyName(),
                print_r($value, true)
            )
        );
    }

    public static function missingFieldValue(Field $field): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MISSING_FIELD_VALUE,
            'A value for the field "{{ field }}" is required, but it is missing or `null`.',
            ['field' => $field->getPropertyName()]
        );
    }

    public static function notCustomFieldsSupport(string $methodName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::NOT_CUSTOM_FIELDS_SUPPORT,
            '{{ methodName }}() is only supported for entities that use the EntityCustomFieldsTrait',
            ['methodName' => $methodName]
        );
    }

    public static function internalFieldAccessNotAllowed(string $property, string $entityClassName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INTERNAL_FIELD_ACCESS_NOT_ALLOWED,
            'Access to property "{{ property }}" not allowed on entity "{{ entityClassName }}".',
            ['property' => $property, 'entityClassName' => $entityClassName]
        );
    }

    public static function propertyNotFound(string $property, string $entityClassName): self
    {
        return new PropertyNotFoundException($property, $entityClassName);
    }

    public static function unsupportedCommandType(WriteCommand $command): HttpException
    {
        return new UnsupportedCommandTypeException($command);
    }

    public static function parentFieldNotFound(EntityDefinition $definition): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PARENT_FIELD_NOT_FOUND_EXCEPTION,
            'Can not find parent property \'parent\' field for definition {{ definition }',
            ['definition' => $definition->getEntityName()]
        );
    }

    public static function invalidParentAssociation(EntityDefinition $definition, Field $parentField): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_PARENT_ASSOCIATION_EXCEPTION,
            'Parent property for {{ definition }} expected to be an ManyToOneAssociationField got {{ fieldDefinition }}',
            ['definition' => $definition->getEntityName(), 'fieldDefinition' => $parentField::class]
        );
    }

    public static function cannotFindParentStorageField(EntityDefinition $definition): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CANNOT_FIND_PARENT_STORAGE_FIELD,
            'Can not find FkField for parent property definition {{ definition }}',
            ['definition' => $definition->getEntityName()]
        );
    }

    public static function parentFieldForeignKeyConstraintMissing(EntityDefinition $definition, Field $parentField): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PARENT_FIELD_KEY_CONSTRAINT_MISSING,
            'Foreign key property {{ propertyName }} of parent association in definition {{ definition }} expected to be an FkField got %s',
            [
                'definition' => $definition->getEntityName(),
                'propertyName' => $parentField->getPropertyName(),
                'propertyClass' => $parentField::class,
            ]
        );
    }

    public static function primaryKeyNotProvided(EntityDefinition $definition, Field $field): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PRIMARY_KEY_NOT_PROVIDED,
            'Expected primary key field {{ propertyName }} for definition {{ definition }} not provided',
            ['definition' => $definition->getEntityName(), 'propertyName' => $field->getPropertyName()]
        );
    }

    public static function notAnInstanceOfEntityCollection(string $collectionClass): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::NOT_AN_INSTANCE_OF_ENTITY_COLLECTION,
            'Collection class "{{ collectionClass }}" has to be an instance of EntityCollection',
            ['collectionClass' => $collectionClass]
        );
    }

    public static function referenceFieldNotFound(string $referenceField, string $referenceEntity, string $entity): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::REFERENCE_FIELD_NOT_FOUND,
            'Reference field "{{ referenceField }}" not found in entity definition "{{ referenceEntity }}" for entity "{{ entity }}"',
            ['referenceField' => $referenceField, 'referenceEntity' => $referenceEntity, 'entity' => $entity]
        );
    }

    public static function noIdForAssociation(string $entityName, string $propertyName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::NO_ID_FOR_ASSOCIATION,
            'Paginated to-many associations must have an ID field. No ID field found for association {{ entityName }}.{{ propertyName }}',
            ['entityName' => $entityName, 'propertyName' => $propertyName]
        );
    }

    public static function missingAssociation(string $entityName, string $propertyName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MISSING_ASSOCIATION,
            'Can not find association by property name {{ propertyName }} in entity {{ entityName }}',
            ['entityName' => $entityName, 'propertyName' => $propertyName]
        );
    }

    public static function noInverseAssociationFound(string $propertyName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::NO_INVERSE_ASSOCIATION_FOUND,
            'No inverse many-to-many association found for association {{ propertyName }}',
            ['propertyName' => $propertyName]
        );
    }

    public static function parentAssociationCannotBeFetched(): self
    {
        return new ParentAssociationCanNotBeFetched();
    }

    public static function invalidAggregationQuery(string $message): self
    {
        return new InvalidAggregationQueryException($message);
    }

    /**
     * @param list<class-string<Field>> $supportedFields
     */
    public static function notSupportedFieldForAggregation(string $aggregationType, string $field, string $fieldClass, array $supportedFields): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::NOT_SUPPORTED_FIELD_FOR_AGGREGATION,
            'Provided field "{{ field }}" of type "{{ fieldClass }}" is not supported in "{{ aggregationType }}" (supported fields: {{ supportedFields }})',
            ['aggregationType' => $aggregationType, 'field' => $field, 'fieldClass' => $fieldClass, 'supportedFields' => implode(', ', $supportedFields)]
        );
    }

    /**
     * @param list<DateHistogramAggregation::PER_*> $allowedIntervals
     */
    public static function invalidDateHistogramInterval(string $interval, array $allowedIntervals): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_DATE_HISTOGRAM_INTERVAL,
            'Provided date histogram interval "{{ interval }}" is not supported. Supported intervals: {{ allowedIntervals }}.',
            ['interval' => $interval, 'allowedIntervals' => implode(', ', $allowedIntervals)]
        );
    }

    public static function invalidTimeZone(string $timeZone): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_TIMEZONE,
            'Given "{{ timeZone }}" is not a valid timezone',
            ['timeZone' => $timeZone]
        );
    }

    public static function invalidEntityUuidException(string $uuid): InvalidEntityUuidException
    {
        return new InvalidEntityUuidException($uuid);
    }

    public static function invalidEnumField(string $field, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_ENUM_FIELD,
            'Expected "{{ field }}" to be a BackedEnum. Got "{{ actualType }}" instead.',
            ['field' => $field, 'actualType' => $actualType]
        );
    }

    public static function invalidWriteConstraintViolation(ConstraintViolationList $violationList, string $getPath): WriteConstraintViolationException
    {
        return new WriteConstraintViolationException($violationList, $getPath);
    }

    public static function definitionNotFound(string $entity): DefinitionNotFoundException
    {
        return new DefinitionNotFoundException($entity);
    }

    public static function accessorNotAllowedInApiScope(string $accessor): ApiProtectionException
    {
        return new ApiProtectionException($accessor);
    }

    public static function runtimeFieldInCriteria(string $accessor): RuntimeFieldInCriteriaException
    {
        return new RuntimeFieldInCriteriaException($accessor);
    }

    public static function entityRepositoryNotFound(string $entity): EntityRepositoryNotFoundException
    {
        return new EntityRepositoryNotFoundException($entity);
    }

    public static function foreignKeyNotFoundInDefinition(string $association, string $entityDefinition): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::FOREIGN_KEY_NOT_FOUND_IN_DEFINITION,
            'Foreign key for association "{{ association }}" not found. Please add one to "{{ entityDefinition }}"',
            ['association' => $association, 'entityDefinition' => $entityDefinition]
        );
    }

    public static function atomicTransactionFailed(\Throwable $failure): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ATOMIC_TRANSACTION_FAILED,
            'The atomic transaction was rolled back, because the exception of a failed nested transaction was caught. Use RetryableTransaction::recoverable() for writes which are allowed to fail. Original error: {{ message }}',
            ['message' => $failure->getMessage()],
            $failure
        );
    }

    public static function invalidChunkSize(int $size): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_CHUNK_SIZE,
            'Parameter $chunkSize needs to be a positive integer starting with 1, "{{ size }}" given',
            ['size' => $size]
        );
    }

    public static function unsupportedQueryFilter(string $query): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::UNSUPPORTED_QUERY_FILTER,
            'Unsupported query {{ query }}',
            ['query' => $query]
        );
    }

    public static function versionFieldNotFound(string $field): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::VERSION_FIELD_NOT_FOUND,
            'Field "{{ field }}" is missing a reference version field',
            ['field' => $field]
        );
    }

    public static function fieldNotFound(string $field): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::FIELD_NOT_FOUND,
            'Field "{{ field }}" not found',
            ['field' => $field]
        );
    }

    public static function hookInjectionException(Hook $hook, string $class, string $required): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::HOOK_INJECTION_EXCEPTION,
            'Class {{ class }} is only executable in combination with hooks that implement the {{ required }} interface. Hook {{ hook }} does not implement this interface',
            ['class' => $class, 'required' => $required, 'hook' => $hook]
        );
    }

    public static function invalidSortingDirection(string $direction): self
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new InvalidSortingDirectionException($direction);
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_SORT_DIRECTION,
            'The given sort direction "{{ direction }}" is invalid.',
            ['direction' => $direction]
        );
    }

    /**
     * @phpstan-ignore phpat.restrictNamespacesInCore (Don't do that! This will be fixed with the next major version as it is not used anymore)
     */
    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function configNotFound(): self|ElasticsearchProductException
    {
        /** @phpstan-ignore phpat.restrictNamespacesInCore */
        if (!Feature::isActive('v6.8.0.0') && class_exists(ElasticsearchProductException::class)) {
            /** @phpstan-ignore phpat.restrictNamespacesInCore */
            return ElasticsearchProductException::configNotFound();
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PRODUCT_SEARCH_CONFIGURATION_NOT_FOUND,
            'Configuration for product search definition not found',
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function unmappedField(string $field, EntityDefinition $definition): self|UnmappedFieldException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new UnmappedFieldException($field, $definition);
        }

        return new Exception\UnmappedFieldException($field, $definition);
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function unexpectedFieldType(string $field, string $expectedField): self|\RuntimeException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_UNEXPECTED_FIELD_TYPE,
            'Expected field "{{ field }}" to be instance of {{ expectedField }}',
            ['field' => $field, 'expectedField' => $expectedField]
        );
    }

    public static function invalidIdentifier(string $identifier): self|\InvalidArgumentException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new \InvalidArgumentException('Backtick, quote, question mark, colon, semicolon, backslash, SQL comment marker, or control character not allowed in identifier');
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::DBAL_INVALID_IDENTIFIER,
            'Backtick, quote, question mark, colon, semicolon, backslash, SQL comment marker, or control character not allowed in identifier "{{ identifier }}"',
            ['identifier' => $identifier]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function missingVersionField(string $definitionClass): self|\RuntimeException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_MISSING_VERSION_FIELD,
            'Missing `VersionField` in "{{ definitionClass }}"',
            ['definitionClass' => $definitionClass]
        );
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed with the next major as it is unused
     */
    public static function entityNotVersionable(string $entityName): self
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0'),
        );

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ENTITY_NOT_VERSIONABLE,
            'Entity {{ entityName }} is not versionable',
            ['entityName' => $entityName]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function noTranslationDefinition(string $entityName): self|\RuntimeException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_NO_TRANSLATION_DEFINITION,
            'Entity "{{ entityName }}" has no translation definition',
            ['entityName' => $entityName]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function missingTranslatedStorageAwareProperty(string $propertyName, string $translationEntityName): self|\RuntimeException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_MISSING_TRANSLATED_STORAGE_AWARE_PROPERTY,
            'Missing translated storage aware property "{{ propertyName }}" in "{{ translationEntityName }}"',
            ['propertyName' => $propertyName, 'translationEntityName' => $translationEntityName]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function primaryKeyNotStorageAware(): self|\RuntimeException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_PRIMARY_KEY_NOT_STORAGE_AWARE,
            'Primary key fields has to be an instance of StorageAware'
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function onlyStorageAwareFieldsInReadCondition(): self|\RuntimeException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_ONLY_STORAGE_AWARE_FIELDS_IN_READ_CONDITION,
            'Only storage aware fields are supported in read condition'
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function onlyStorageAwareFieldsAsTranslated(): self|\RuntimeException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_ONLY_STORAGE_AWARE_FIELDS_AS_TRANSLATED,
            'Only storage aware fields are supported as translated field'
        );
    }

    public static function fieldAccessorBuilderNotFound(string $propertyName): self|FieldAccessorBuilderNotFoundException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new FieldAccessorBuilderNotFoundException($propertyName);
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_FIELD_ACCESSOR_BUILDER_NOT_FOUND,
            'Field accessor builder not found for property "{{ propertyName }}"',
            ['propertyName' => $propertyName]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function cannotBuildAccessor(string $propertyName, string $root): self|\RuntimeException
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_CANNOT_BUILD_ACCESSOR,
            'Can not build accessor for field "{{ propertyName }}" on root "{{ root }}"',
            ['propertyName' => $propertyName, 'root' => $root]
        );
    }

    /**
     * @param class-string $associationClass
     */
    public static function unexpectedAssociationFieldClass(string $associationClass): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_UNEXPECTED_ASSOCIATION_FIELD_CLASS,
            'Unknown association class provided "{{ associationClass }}"',
            ['associationClass' => $associationClass]
        );
    }

    /**
     * @param class-string|null $fieldClass
     */
    public static function expectedAssociationFieldInFirstLevelOfJoinGroup(?string $fieldClass): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_EXPECTED_ASSOCIATION_FIELD_IN_FIRST_LEVEL_OF_JOIN_GROUP,
            'Expected association field in first level of join group, got "{{ fieldClass }}"',
            ['fieldClass' => $fieldClass]
        );
    }

    public static function unexpectedConstraintType(Constraint $constraint, string $expectedType): ValidatorException
    {
        return new UnexpectedTypeException($constraint, $expectedType);
    }

    public static function entityIndexerNotFound(string $name): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::ENTITY_INDEXER_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'entity indexer', 'field' => 'name', 'value' => $name],
        );
    }

    public static function scoreNotFound(string $id): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'FRAMEWORK__DAL_ID_SEARCH_SCORE_NOT_FOUND',
            'No score available for ID: "{{ id }}"',
            ['id' => $id],
        );
    }

    /**
     * @param array<string, list<array<string, mixed>>> $restrictions
     */
    public static function restrictDeleteViolations(EntityDefinition $definition, array $restrictions): RestrictDeleteViolationException
    {
        return new RestrictDeleteViolationException($definition, [new RestrictDeleteViolation($restrictions)]);
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function invalidSyncOperationException(string $message): self|InvalidSyncOperationException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new InvalidSyncOperationException($message);
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_SYNC_OPERATION_EXCEPTION,
            $message
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function invalidPriceFieldType(string $type): self|InvalidPriceFieldTypeException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return new InvalidPriceFieldTypeException($type);
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'FRAMEWORK__INVALID_PRICE_FIELD_TYPE',
            'The price field does not contain a valid "type" value. Received {{ type }}',
            ['type' => $type]
        );
    }

    public static function invalidCompressedCriteriaParameter(string $message): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_COMPRESSED_CRITERIA_PARAMETER,
            'Invalid _criteria parameter: {{ message }}',
            ['message' => $message]
        );
    }

    public static function foreignKeyHasNoAssociationField(string $foreignKeyName, string $entityDefinitionClassName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::FOREIGN_KEY_HAS_NO_ASSOCIATION_FIELD,
            'FkField {{ foreignKeyName }} has no configured OneToOneAssociationField or ManyToOneAssociationField in entity definition "{{ entityDefinitionClassName }}"',
            ['foreignKeyName' => $foreignKeyName, 'entityDefinitionClassName' => $entityDefinitionClassName]
        );
    }

    public static function wrongFieldTypeForExtension(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::WRONG_FIELD_TYPE_FOR_EXTENSION,
            'Only AssociationFields, FkFields/ReferenceVersionFields for a ManyToOneAssociationField or fields flagged as Runtime can be added as Extension.',
        );
    }

    public static function serializedFieldRequiresIndexer(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DBAL_SERIALIZED_FIELD_REQUIRES_INDEXER,
            'Serialized fields can only be written by an indexer.',
        );
    }

    public static function invalidWriteContext(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_WRITE_CONTEXT,
            $message,
        );
    }

    public static function treeUpdateError(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::TREE_UPDATER_ERROR,
            $message,
        );
    }

    public static function associationNotInherited(string $association): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ASSOCIATION_NOT_INHERITED,
            'Association "{{ association }}" is not marked as inherited',
            ['association' => $association],
        );
    }

    /**
     * @param list<string> $permissions
     */
    public static function missingPrivileges(array $permissions): ShopwareHttpException
    {
        return new MissingPrivilegeException($permissions);
    }

    public static function entityHydratorError(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ENTITY_HYDRATOR_ERROR,
            $message,
        );
    }

    public static function translationDefinitionParentMissing(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::TRANSLATION_DEFINITION_PARENT_MISSING,
            'Translation entity definitions always need a parent definition',
        );
    }

    public static function translationDefinitionParentClassNotImplemented(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::TRANSLATION_DEFINITION_PARENT_CLASS_NOT_IMPLEMENTED,
            '`getParentDefinitionClass` not implemented',
        );
    }

    /**
     * @param array<string, string> $paths
     */
    public static function unableToLoadPath(string $path, array $paths): UnableToLoadPathException
    {
        return new UnableToLoadPathException($path, $paths);
    }
}
