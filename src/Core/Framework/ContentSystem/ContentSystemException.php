<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem;

use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\ElementIdRule;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Breakpoint;
use Shopware\Core\Framework\ContentSystem\Layout\Field\StoredElementListFieldSerializer;
use Shopware\Core\Framework\ContentSystem\Rendering\WiringPlanner;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * @final
 */
#[Package('framework')]
class ContentSystemException extends HttpException
{
    public const LAYOUT_ASSIGNMENT_NOT_FOUND = 'CONTENT_SYSTEM__LAYOUT_ASSIGNMENT_NOT_FOUND';
    public const LAYOUT_NOT_FOUND = 'CONTENT_SYSTEM__LAYOUT_NOT_FOUND';
    public const INVALID_MAP_KEY = 'CONTENT_SYSTEM__INVALID_MAP_KEY';
    public const INVALID_MAP_VALUE = 'CONTENT_SYSTEM__INVALID_MAP_VALUE';
    public const DATA_LOADER_NOT_REGISTERED = 'CONTENT_SYSTEM__DATA_LOADER_NOT_REGISTERED';
    public const CONFIG_SERIALIZER_NOT_REGISTERED = 'CONTENT_SYSTEM__CONFIG_SERIALIZER_NOT_REGISTERED';
    public const INVALID_FIELD_TYPE = 'CONTENT_SYSTEM__INVALID_FIELD_TYPE';
    public const INVALID_FIELD_VALUE_TYPE = 'CONTENT_SYSTEM__INVALID_FIELD_VALUE_TYPE';
    public const INVALID_FIELD_VALUE_RANGE = 'CONTENT_SYSTEM__INVALID_FIELD_VALUE_RANGE';
    public const ELEMENT_NOT_FOUND = 'CONTENT_SYSTEM__ELEMENT_NOT_FOUND';
    public const DUPLICATE_ELEMENT_ID = 'CONTENT_SYSTEM__DUPLICATE_ELEMENT_ID';
    public const CONTEXT_DELIVERY_MISSING = 'CONTENT_SYSTEM__CONTEXT_DELIVERY_MISSING';
    public const NO_FACTORY_CAN_HANDLE = 'CONTENT_SYSTEM__NO_FACTORY_CAN_HANDLE';
    public const INVALID_ENTITY_PATH = 'CONTENT_SYSTEM__INVALID_ENTITY_PATH';
    public const CONTEXT_PATH_NOT_RESOLVABLE = 'CONTENT_SYSTEM__CONTEXT_PATH_NOT_RESOLVABLE';
    public const REDISTRIBUTE_DOTTED_PATH = 'CONTENT_SYSTEM__REDISTRIBUTE_DOTTED_PATH';
    public const REDISTRIBUTE_CONFLICT = 'CONTENT_SYSTEM__REDISTRIBUTE_CONFLICT';
    public const CONSUMER_ALIAS_WITHOUT_REDISTRIBUTE = 'CONTENT_SYSTEM__CONSUMER_ALIAS_WITHOUT_REDISTRIBUTE';
    public const PROPERTY_ALIAS_WITH_DOT_NOTATION = 'CONTENT_SYSTEM__PROPERTY_ALIAS_WITH_DOT_NOTATION';
    public const PROPERTY_ALIAS_COLLISION = 'CONTENT_SYSTEM__PROPERTY_ALIAS_COLLISION';
    public const ROOT_SCOPE_WITH_REDISTRIBUTE = 'CONTENT_SYSTEM__ROOT_SCOPE_WITH_REDISTRIBUTE';
    public const PROVIDER_DELIVERY_COLLISION = 'CONTENT_SYSTEM__PROVIDER_DELIVERY_COLLISION';
    public const ROUTES_ALREADY_LOADED = 'CONTENT_SYSTEM__ROUTES_ALREADY_LOADED';
    public const MISSING_EXTENDS_ANNOTATION = 'CONTENT_SYSTEM__MISSING_EXTENDS_ANNOTATION';
    public const UNSUPPORTED_TYPE_NODE = 'CONTENT_SYSTEM__UNSUPPORTED_TYPE_NODE';
    public const UNRESOLVABLE_TYPE_CLASS = 'CONTENT_SYSTEM__UNRESOLVABLE_TYPE_CLASS';
    public const ELEMENT_TYPE_DUPLICATE = 'CONTENT_SYSTEM__ELEMENT_TYPE_DUPLICATE';
    public const ELEMENT_TYPES_INVALID = 'CONTENT_SYSTEM__ELEMENT_TYPES_INVALID';
    public const ELEMENT_TYPE_LOAD_FAILED = 'CONTENT_SYSTEM__ELEMENT_TYPE_LOAD_FAILED';
    public const ELEMENT_TYPE_NOT_FOUND = 'CONTENT_SYSTEM__ELEMENT_TYPE_NOT_FOUND';
    public const ELEMENT_TYPE_INVALID_FILENAME = 'CONTENT_SYSTEM__ELEMENT_TYPE_INVALID_FILENAME';
    public const LAYOUT_PRESET_DUPLICATE = 'CONTENT_SYSTEM__LAYOUT_PRESET_DUPLICATE';
    public const LAYOUT_PRESET_LOAD_FAILED = 'CONTENT_SYSTEM__LAYOUT_PRESET_LOAD_FAILED';
    public const LAYOUT_PRESET_NOT_FOUND = 'CONTENT_SYSTEM__LAYOUT_PRESET_NOT_FOUND';
    public const LAYOUT_PRESETS_INVALID = 'CONTENT_SYSTEM__LAYOUT_PRESETS_INVALID';
    public const LAYOUT_PRESET_INVALID_FILENAME = 'CONTENT_SYSTEM__LAYOUT_PRESET_INVALID_FILENAME';
    public const LAYOUT_PRESET_CIRCULAR_REFERENCE = 'CONTENT_SYSTEM__LAYOUT_PRESET_CIRCULAR_REFERENCE';
    public const LAYOUT_PRESET_UNKNOWN_REFERENCE = 'CONTENT_SYSTEM__LAYOUT_PRESET_UNKNOWN_REFERENCE';
    public const LAYOUT_PRESET_TOO_MANY_REFERENCES = 'CONTENT_SYSTEM__LAYOUT_PRESET_TOO_MANY_REFERENCES';
    public const UNKNOWN_ENTITY_TYPE = 'CONTENT_SYSTEM__UNKNOWN_ENTITY_TYPE';
    public const UNKNOWN_LOADER_ENTITY = 'CONTENT_SYSTEM__UNKNOWN_LOADER_ENTITY';
    public const ENTITY_TYPE_RESOLUTION_UNSUPPORTED = 'CONTENT_SYSTEM__ENTITY_TYPE_RESOLUTION_UNSUPPORTED';
    public const INVALID_LAYOUT_STRUCTURE = 'CONTENT_SYSTEM__INVALID_LAYOUT_STRUCTURE';
    public const MUTATION_TARGET_NOT_FOUND = 'CONTENT_SYSTEM__MUTATION_TARGET_NOT_FOUND';
    public const MUTATION_CYCLE = 'CONTENT_SYSTEM__MUTATION_CYCLE';
    public const MUTATION_SLOT_REQUIRED = 'CONTENT_SYSTEM__MUTATION_SLOT_REQUIRED';
    public const MUTATION_INVALID_WRAP_TARGETS = 'CONTENT_SYSTEM__MUTATION_INVALID_WRAP_TARGETS';
    public const MUTATION_UNKNOWN_TYPE = 'CONTENT_SYSTEM__MUTATION_UNKNOWN_TYPE';
    public const MUTATION_PROPERTY_UNKNOWN = 'CONTENT_SYSTEM__MUTATION_PROPERTY_UNKNOWN';
    public const MUTATION_PROPERTY_CONFLICT = 'CONTENT_SYSTEM__MUTATION_PROPERTY_CONFLICT';
    public const MUTATION_PROPERTY_VALUE_REJECTED = 'CONTENT_SYSTEM__MUTATION_PROPERTY_VALUE_REJECTED';
    public const MUTATION_PROPERTY_LANGUAGE_KEY_INVALID = 'CONTENT_SYSTEM__MUTATION_PROPERTY_LANGUAGE_KEY_INVALID';
    public const MUTATION_PROPERTY_NOT_TRANSLATABLE = 'CONTENT_SYSTEM__MUTATION_PROPERTY_NOT_TRANSLATABLE';
    public const MUTATION_ITEM_BINDING_DETACHED = 'CONTENT_SYSTEM__MUTATION_ITEM_BINDING_DETACHED';

    public const LAYOUT_VERSION_CONFLICT = 'CONTENT_SYSTEM__LAYOUT_VERSION_CONFLICT';
    public const INVALID_REVISION_ID = 'CONTENT_SYSTEM__INVALID_REVISION_ID';
    public const CONTENT_LAYOUT_NOT_FOUND = 'CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND';
    public const CONTENT_LAYOUT_DRAFT_NOT_FOUND = 'CONTENT_SYSTEM__CONTENT_LAYOUT_DRAFT_NOT_FOUND';
    public const CONTENT_LAYOUT_REVISION_NOT_FOUND = 'CONTENT_SYSTEM__CONTENT_LAYOUT_REVISION_NOT_FOUND';
    public const LAYOUT_PUBLISH_CONFLICT = 'CONTENT_SYSTEM__LAYOUT_PUBLISH_CONFLICT';
    public const PREVIEW_PAYLOAD_STORE_FAILED = 'CONTENT_SYSTEM__PREVIEW_PAYLOAD_STORE_FAILED';
    public const PREVIEW_PAYLOAD_INVALID = 'CONTENT_SYSTEM__PREVIEW_PAYLOAD_INVALID';
    public const UNKNOWN_ROOT_SOURCE = 'CONTENT_SYSTEM__UNKNOWN_ROOT_SOURCE';
    public const ROOT_SOURCE_RESOLUTION_UNSUPPORTED = 'CONTENT_SYSTEM__ROOT_SOURCE_RESOLUTION_UNSUPPORTED';
    public const NONE_SOURCE_NOT_RENDERABLE = 'CONTENT_SYSTEM__NONE_SOURCE_NOT_RENDERABLE';
    public const ROOT_SOURCE_ASSIGNMENT_MISMATCH = 'CONTENT_SYSTEM__ROOT_SOURCE_ASSIGNMENT_MISMATCH';
    public const UNKNOWN_REQUEST_FIELD = 'CONTENT_SYSTEM__UNKNOWN_REQUEST_FIELD';
    public const UNSUPPORTED_STYLE_VALUE_TYPE = 'CONTENT_SYSTEM__UNSUPPORTED_STYLE_VALUE_TYPE';
    public const STYLE_OPTION_DUPLICATE = 'CONTENT_SYSTEM__STYLE_OPTION_DUPLICATE';
    public const STYLE_OPTION_LOAD_FAILED = 'CONTENT_SYSTEM__STYLE_OPTION_LOAD_FAILED';
    public const STYLE_OPTION_INVALID_FILENAME = 'CONTENT_SYSTEM__STYLE_OPTION_INVALID_FILENAME';
    public const BINDING_SPECIFICATION_DUPLICATE = 'CONTENT_SYSTEM__BINDING_SPECIFICATION_DUPLICATE';
    public const BINDING_SPECIFICATION_LOAD_FAILED = 'CONTENT_SYSTEM__BINDING_SPECIFICATION_LOAD_FAILED';
    public const BINDING_SPECIFICATION_NOT_FOUND = 'CONTENT_SYSTEM__BINDING_SPECIFICATION_NOT_FOUND';
    public const BINDING_TYPE_MISMATCH = 'CONTENT_SYSTEM__BINDING_TYPE_MISMATCH';
    public const BINDING_SPECIFICATION_UNKNOWN_TYPE = 'CONTENT_SYSTEM__BINDING_SPECIFICATION_UNKNOWN_TYPE';
    public const BINDING_SPECIFICATION_CANONICALIZATION_FAILED = 'CONTENT_SYSTEM__BINDING_SPECIFICATION_CANONICALIZATION_FAILED';
    public const PROPERTY_NOT_MAPPABLE = 'CONTENT_SYSTEM__PROPERTY_NOT_MAPPABLE';
    public const MAPPING_ROOT_SOURCE_MISSING = 'CONTENT_SYSTEM__MAPPING_ROOT_SOURCE_MISSING';
    public const UNKNOWN_MAPPING_PATH = 'CONTENT_SYSTEM__UNKNOWN_MAPPING_PATH';
    public const INVALID_MAPPING_SOURCE = 'CONTENT_SYSTEM__INVALID_MAPPING_SOURCE';
    public const MAPPING_TYPE_MISMATCH = 'CONTENT_SYSTEM__MAPPING_TYPE_MISMATCH';
    public const INVALID_MAPPING_CANDIDATE_PATH = 'CONTENT_SYSTEM__INVALID_MAPPING_CANDIDATE_PATH';
    public const MAPPING_CANDIDATE_PATH_MISMATCH = 'CONTENT_SYSTEM__MAPPING_CANDIDATE_PATH_MISMATCH';
    public const MAPPING_CONTEXT_TYPE_MISMATCH = 'CONTENT_SYSTEM__MAPPING_CONTEXT_TYPE_MISMATCH';
    public const ITEM_MAPPING_OUTSIDE_REPEATED_SLOT = 'CONTENT_SYSTEM__ITEM_MAPPING_OUTSIDE_REPEATED_SLOT';
    public const UNKNOWN_INLINE_MAPPING_PATH = 'CONTENT_SYSTEM__UNKNOWN_INLINE_MAPPING_PATH';
    public const MALFORMED_INLINE_MAPPING_TOKEN = 'CONTENT_SYSTEM__MALFORMED_INLINE_MAPPING_TOKEN';
    public const INLINE_MAPPING_VALUE_NOT_STRINGIFIABLE = 'CONTENT_SYSTEM__INLINE_MAPPING_VALUE_NOT_STRINGIFIABLE';
    public const INLINE_MAPPING_TOKEN_IN_MARKUP = 'CONTENT_SYSTEM__INLINE_MAPPING_TOKEN_IN_MARKUP';
    public const INLINE_MAPPING_REQUIRES_ROOT_SOURCE = 'CONTENT_SYSTEM__INLINE_MAPPING_REQUIRES_ROOT_SOURCE';
    public const INLINE_MAPPING_INPUT_TOO_LARGE = 'CONTENT_SYSTEM__INLINE_MAPPING_INPUT_TOO_LARGE';
    public const INLINE_MAPPING_EXPANSION_TOO_LARGE = 'CONTENT_SYSTEM__INLINE_MAPPING_EXPANSION_TOO_LARGE';
    public const INLINE_MAPPING_PARSING_FAILED = 'CONTENT_SYSTEM__INLINE_MAPPING_PARSING_FAILED';
    public const BINDING_SPECIFICATION_RESERVED_ID = 'CONTENT_SYSTEM__BINDING_SPECIFICATION_RESERVED_ID';
    public const BINDING_SPECIFICATION_DEFAULT_AMBIGUOUS = 'CONTENT_SYSTEM__BINDING_SPECIFICATION_DEFAULT_AMBIGUOUS';
    public const BINDING_ROOT_SOURCE_NOT_SCOPED = 'CONTENT_SYSTEM__BINDING_ROOT_SOURCE_NOT_SCOPED';
    public const BOX_SPACING_TOKENIZATION_FAILED = 'CONTENT_SYSTEM__BOX_SPACING_TOKENIZATION_FAILED';
    public const BOX_SPACING_INVALID_VALUE = 'CONTENT_SYSTEM__BOX_SPACING_INVALID_VALUE';
    public const LAYOUT_WRITE_MEMO_MISSING = 'CONTENT_SYSTEM__LAYOUT_WRITE_MEMO_MISSING';
    public const LOADER_INPUT_NOT_DECLARED = 'CONTENT_SYSTEM__LOADER_INPUT_NOT_DECLARED';
    public const LOADER_INPUT_UNRESOLVED = 'CONTENT_SYSTEM__LOADER_INPUT_UNRESOLVED';
    public const LOADER_INPUT_TYPE_MISMATCH = 'CONTENT_SYSTEM__LOADER_INPUT_TYPE_MISMATCH';
    public const LOADER_CONFIG_KEY_WITHOUT_PROPERTY = 'CONTENT_SYSTEM__LOADER_CONFIG_KEY_WITHOUT_PROPERTY';
    public const RESOLVED_VALUE_INDEX_MISSING = 'CONTENT_SYSTEM__RESOLVED_VALUE_INDEX_MISSING';
    public const FIELD_SELECTION_NOT_SUPPORTED = 'CONTENT_SYSTEM__FIELD_SELECTION_NOT_SUPPORTED';
    public const UNSUPPORTED_PROPERTY_VALUE_TYPE = 'CONTENT_SYSTEM__UNSUPPORTED_PROPERTY_VALUE_TYPE';
    public const INVALID_ELEMENT_ID = 'CONTENT_SYSTEM__INVALID_ELEMENT_ID';
    public const TRANSLATION_SHAPE_INVALID = 'CONTENT_SYSTEM__TRANSLATION_SHAPE_INVALID';
    public const LAYOUT_LABEL_NOT_FOUND = 'CONTENT_SYSTEM__LAYOUT_LABEL_NOT_FOUND';
    public const LAYOUT_LABEL_NAME_NOT_UNIQUE = 'CONTENT_SYSTEM__LAYOUT_LABEL_NAME_NOT_UNIQUE';
    public const LAYOUT_OVERVIEW_VIEW_NOT_FOUND = 'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_NOT_FOUND';
    public const LAYOUT_OVERVIEW_VIEW_NOT_OWNED = 'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_NOT_OWNED';
    public const LAYOUT_OVERVIEW_VIEW_REQUIRES_USER = 'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_REQUIRES_USER';
    public const LAYOUT_OVERVIEW_VIEW_LIMIT_REACHED = 'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_LIMIT_REACHED';
    public const LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED = 'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED';
    public const INVALID_LAYOUT_OVERVIEW_QUERY = 'CONTENT_SYSTEM__INVALID_LAYOUT_OVERVIEW_QUERY';
    public const LAYOUT_IS_DEFAULT = 'CONTENT_SYSTEM__LAYOUT_IS_DEFAULT';
    public const LAYOUT_LANDING_PAGES_CHANGED = 'CONTENT_SYSTEM__LAYOUT_LANDING_PAGES_CHANGED';
    public const LAYOUT_NOT_ASSIGNABLE = 'CONTENT_SYSTEM__LAYOUT_NOT_ASSIGNABLE';
    public const LAYOUT_CANNOT_BE_DEFAULT = 'CONTENT_SYSTEM__LAYOUT_CANNOT_BE_DEFAULT';
    public const LAYOUT_NAME_NOT_UNIQUE = 'CONTENT_SYSTEM__LAYOUT_NAME_NOT_UNIQUE';

    /**
     * Error codes that mark a defect in client-supplied layout input rather than an internal fault. The
     * diagnostics layer and the draft decode path map only these, per element, to a client-facing result.
     * The DAL layout write remaps these codes, raised by the tree codec or the write boundary, to a write
     * rejection, and separately remaps {@see INVALID_LAYOUT_STRUCTURE} from its duplicate-id check; every
     * other code propagates unchanged.
     *
     * {@see INVALID_MAP_KEY} is one of them because a JSON object member named "5" arrives as an integer PHP
     * array key: a numeric property, data-requirement, slot or context key is a malformed payload the client
     * sent, which is why the DAL write path already rejects it as a layout write rejection rather than a fault.
     *
     * The six element-definition context-wiring codes are here for the same reason: each names a defect in a
     * single element's own consumer or provider map, which the client authored and can correct, and each is
     * raised on the element-local write path ({@see StoredElementCodec::decode()}). Four of them
     * ({@see PROPERTY_ALIAS_COLLISION}, {@see REDISTRIBUTE_DOTTED_PATH}, {@see REDISTRIBUTE_CONFLICT},
     * {@see ROOT_SCOPE_WITH_REDISTRIBUTE}) are additionally raised at render time, by {@see WiringPlanner}, for
     * the trees that never passed the write boundary; the other two are raised on the write path alone. Those
     * four also surface when the codec decodes an already-persisted row carrying such a defect, which is
     * unreadable by design, with no repair.
     */
    public const CLIENT_DEFECT_CODES = [
        self::DATA_LOADER_NOT_REGISTERED,
        self::CONFIG_SERIALIZER_NOT_REGISTERED,
        self::UNKNOWN_LOADER_ENTITY,
        self::INVALID_FIELD_VALUE_TYPE,
        self::INVALID_FIELD_VALUE_RANGE,
        self::CONSUMER_ALIAS_WITHOUT_REDISTRIBUTE,
        self::PROPERTY_ALIAS_WITH_DOT_NOTATION,
        self::PROPERTY_ALIAS_COLLISION,
        self::REDISTRIBUTE_DOTTED_PATH,
        self::REDISTRIBUTE_CONFLICT,
        self::ROOT_SCOPE_WITH_REDISTRIBUTE,
        self::PROVIDER_DELIVERY_COLLISION,
        self::INVALID_MAP_KEY,
        self::INVALID_ELEMENT_ID,
        self::BOX_SPACING_INVALID_VALUE,
    ];

    public static function isClientDefect(\Throwable $exception): bool
    {
        return $exception instanceof self
            && \in_array($exception->getErrorCode(), self::CLIENT_DEFECT_CODES, true);
    }

    public static function dataLoaderNotRegistered(string $requirementType, string $elementType, string $elementId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DATA_LOADER_NOT_REGISTERED,
            'Data loader for requirement type "{{ requirementType }}" not registered. Element type: "{{ elementType }}", element ID: "{{ elementId }}"',
            ['requirementType' => $requirementType, 'elementType' => $elementType, 'elementId' => $elementId]
        );
    }

    // $elementId names the element whose data requirement or specification wiring named the unregistered
    // source, so a client can remove the stale wiring deliberately rather than guessing which element to fix.
    // Optional because not every throw site holds an element id; a caller that does re-throws with it added.
    public static function configSerializerNotRegistered(string $source, ?string $elementId = null): self
    {
        $message = 'Config serializer for source "{{ source }}" is not registered';
        if ($elementId !== null) {
            $message .= '. Element ID: "{{ elementId }}"';
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CONFIG_SERIALIZER_NOT_REGISTERED,
            $message,
            ['source' => $source, 'elementId' => $elementId]
        );
    }

    /**
     * An element id outside the value domain {@see ElementIdRule} states and the decode gate admits; that
     * class carries each exclusion and its reason, and `$reason` here is the phrase it returned.
     *
     * A 500 while still in CLIENT_DEFECT_CODES, the same split {@see invalidFieldValueType()} and
     * {@see invalidMapKey()} take, because a decode-time throw has four audiences and this status answers only
     * the last of them:
     *
     * - the DAL write wraps a catalogued exception, or `INVALID_LAYOUT_STRUCTURE`, into a
     *   `WriteConstraintViolationException` ({@see StoredElementListFieldSerializer::normalize()}), resulting in a
     *   400 response; all other `ContentSystemException`s retain their original error classification;
     * - the strict draft decode ({@see DraftLayoutDecoder::decode()}) re-raises a catalogued code as
     *   `invalidLayoutStructure`, a 400, and lets an uncatalogued one propagate;
     * - the lintable decode the diagnose route runs ({@see DraftLayoutDecoder::decodeLintable()}) collects a
     *   catalogued code as an `invalid_config` violation and answers 200;
     * - the stored-column read catches nothing, so this status IS the response. A rejected id there means
     *   corrupt stored data — an internal fault, on the same argument {@see duplicateElementId()} makes,
     *   though that one is deliberately outside the catalogue while this one is in it.
     *
     * A fifth audience would make this status wrong: an HTTP route decoding REQUEST data through
     * {@see StoredElementCodec::decode()} directly, with neither draft wrapper. The client would have caused
     * the rejection and would see a server error. No such caller exists; adding one means giving it a wrapper,
     * not changing this status.
     */
    public static function invalidElementId(string $id, string $reason): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_ELEMENT_ID,
            'Element id "{{ id }}" is not accepted: it {{ reason }}.',
            ['id' => self::printableId($id), 'reason' => $reason]
        );
    }

    public static function invalidFieldType(string $expectedClass, string $actualClass): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_FIELD_TYPE,
            'Expected field of type {{ expectedClass }}, got {{ actualClass }}',
            ['expectedClass' => $expectedClass, 'actualClass' => $actualClass]
        );
    }

    public static function invalidFieldValueType(string $fieldName, string $expectedType, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_FIELD_VALUE_TYPE,
            'Field {{ fieldName }} expected {{ expectedType }}, got {{ actualType }}',
            ['fieldName' => $fieldName, 'expectedType' => $expectedType, 'actualType' => $actualType]
        );
    }

    public static function invalidFieldValueRange(string $fieldName, int $minimum, int $actual): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_FIELD_VALUE_RANGE,
            'Field {{ fieldName }} expected a minimum of {{ minimum }}, got {{ actual }}',
            ['fieldName' => $fieldName, 'minimum' => $minimum, 'actual' => $actual]
        );
    }

    public static function invalidLoaderConfig(string $source, \Throwable $previous): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_FIELD_VALUE_TYPE,
            'Invalid configuration for data loader source "{{ source }}": {{ reason }}',
            ['source' => $source, 'reason' => $previous->getMessage()],
            $previous,
        );
    }

    /**
     * The four loader-input faults below are loader authoring bugs, never client-supplied layout defects, and
     * are therefore deliberately absent from CLIENT_DEFECT_CODES.
     *
     * @param list<string> $declaredKeys
     */
    public static function loaderInputNotDeclared(string $key, array $declaredKeys): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LOADER_INPUT_NOT_DECLARED,
            'Loader input "{{ key }}" was never declared in the loader\'s configSpecification(). Declared inputs: "{{ declaredKeys }}"',
            ['key' => $key, 'declaredKeys' => implode('", "', $declaredKeys)]
        );
    }

    public static function loaderInputUnresolved(string $key): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LOADER_INPUT_UNRESOLVED,
            'Loader input "{{ key }}" is unresolved. Declare a default for it or read it through a nullable accessor',
            ['key' => $key]
        );
    }

    public static function loaderInputTypeMismatch(string $key, string $expectedType, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LOADER_INPUT_TYPE_MISMATCH,
            'Loader input "{{ key }}" was read as {{ expectedType }}, but resolved to {{ actualType }}',
            ['key' => $key, 'expectedType' => $expectedType, 'actualType' => $actualType]
        );
    }

    public static function loaderConfigKeyWithoutProperty(string $configClass, string $key): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LOADER_CONFIG_KEY_WITHOUT_PROPERTY,
            'Config class "{{ configClass }}" has no public property for the declared config key "{{ key }}"',
            ['configClass' => $configClass, 'key' => $key]
        );
    }

    public static function invalidMapKey(string $mapType, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_MAP_KEY,
            '{{ mapType }} key must be string, got {{ actualType }}',
            ['mapType' => $mapType, 'actualType' => $actualType]
        );
    }

    /**
     * A breakpoint key no {@see Breakpoint} case declares. It carries INVALID_MAP_KEY like every other
     * malformed wiring key, but not {@see invalidMapKey()}'s message: that one reads "key must be string",
     * which is false here — an unknown breakpoint key is a perfectly good string that names nothing.
     *
     * @param list<string> $allowed
     */
    public static function unknownStyleBreakpoint(string $option, string $breakpoint, array $allowed): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_MAP_KEY,
            'Style option "{{ option }}" has no breakpoint "{{ breakpoint }}"; expected one of {{ allowed }}.',
            ['option' => $option, 'breakpoint' => $breakpoint, 'allowed' => implode(', ', $allowed)]
        );
    }

    public static function invalidMapValue(string $mapType, string $key, string $expectedType, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_MAP_VALUE,
            '{{ mapType }} value for "{{ key }}" must be {{ expectedType }}, got {{ actualType }}',
            ['mapType' => $mapType, 'key' => $key, 'expectedType' => $expectedType, 'actualType' => $actualType]
        );
    }

    /**
     * A producer defect rather than client input, so it is a 500 and deliberately absent from
     * {@see self::CLIENT_DEFECT_CODES}: whatever filled the property handed over a value type the rendered
     * model does not admit, which no layout a client can send produces on its own.
     */
    public static function unsupportedPropertyValueType(string $key, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::UNSUPPORTED_PROPERTY_VALUE_TYPE,
            'Rendered element property "{{ key }}" holds a value of unsupported type {{ actualType }}; permitted are scalars, null, arrays of those, Struct, DateTimeInterface and BackedEnum',
            ['key' => $key, 'actualType' => $actualType]
        );
    }

    public static function layoutAssignmentNotFound(string $entityType, string $entityId, string $salesChannelId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::LAYOUT_ASSIGNMENT_NOT_FOUND,
            'No layout assignment found for {{ entityType }} "{{ entityId }}" in sales channel "{{ salesChannelId }}"',
            ['entityType' => $entityType, 'entityId' => $entityId, 'salesChannelId' => $salesChannelId]
        );
    }

    // Distinct from contentLayoutNotFound() on purpose: this is the Store-API render-time 500 (a missing layout
    // here is a configuration error), while contentLayoutNotFound() is the Admin mutation 404 for an unknown {layoutId}.
    public static function layoutNotFound(string $layoutId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LAYOUT_NOT_FOUND,
            'Content layout with ID "{{ layoutId }}" does not exist. This indicates a configuration error.',
            ['layoutId' => $layoutId]
        );
    }

    public static function elementNotFound(string $elementId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::ELEMENT_NOT_FOUND,
            'Element with ID "{{ elementId }}" not found in layout',
            ['elementId' => $elementId]
        );
    }

    /**
     * A served layout is stored data, not client input, so a corrupt one is an internal fault rather than a
     * client defect: deliberately absent from {@see self::CLIENT_DEFECT_CODES}. Element ids are unique across
     * a forest by contract, and the DAL write enforces it through `StoredTree::duplicateElementIds()`. The read path runs
     * no validation, so a raw-SQL or migration write, or a preparation listener replacing the stored tree, can
     * put a repeated id in front of a consumer whose correctness depends on the invariant — and so can a
     * finalization listener replacing the rendered tree, which is why the rendered forest is checked as well
     * as the stored one.
     */
    public static function duplicateElementId(string $elementId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::DUPLICATE_ELEMENT_ID,
            'Served forest is corrupt: element ID "{{ elementId }}" appears more than once, and element IDs must be unique across a forest. Re-save the layout through the DAL write, which rejects a repeated ID, and make sure no rendering listener that replaces the tree introduces one.',
            ['elementId' => $elementId]
        );
    }

    /**
     * A translatable property holds one value per language as a language map, and serving collapses that map
     * to the request language before any rendering step runs. Where the collapse runs, a value that is not a
     * language map, or whose selected entry does not match the declared primitive, is an internal fault rather
     * than a client defect, and is deliberately absent from {@see self::CLIENT_DEFECT_CODES} — the same reading
     * {@see invalidElementId()} and {@see duplicateElementId()} state. Every client-supplied path rejects the
     * wrong shape earlier, the strict write with a 400 and the draft routes with a reported violation, so a wrong
     * shape here means the write constraints were bypassed or a preparation listener introduced it after a
     * conforming read.
     */
    public static function translationShapeInvalid(string $elementId, string $key, string $declaredType, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::TRANSLATION_SHAPE_INVALID,
            'Property "{{ key }}" of element "{{ elementId }}" is declared {{ declaredType }} and must hold a language map of its primitive, but holds {{ actualType }}.',
            ['elementId' => $elementId, 'key' => $key, 'declaredType' => $declaredType, 'actualType' => $actualType]
        );
    }

    /**
     * An internal fault, never client input: a context delivery index is total over the forest it was built
     * from, so a missing element id means the index and the tree being rendered came from different forests.
     * Deliberately not a 404 and deliberately absent from {@see self::CLIENT_DEFECT_CODES} — no layout a
     * client can send produces this.
     */
    public static function contextDeliveryMissing(string $elementId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CONTEXT_DELIVERY_MISSING,
            'No context delivery recorded for element "{{ elementId }}"; the delivery index was built from a different forest',
            ['elementId' => $elementId]
        );
    }

    /**
     * An internal fault, never a client defect: the pipeline builds a resolved-value index whenever the served
     * format asks for one, and every format that reads the index asks, so a render result reaching an
     * index-reading encoder without one is a broken wiring invariant. Deliberately absent from
     * {@see self::CLIENT_DEFECT_CODES} — a served layout is stored data, not client input.
     */
    public static function resolvedValueIndexMissing(string $layoutId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::RESOLVED_VALUE_INDEX_MISSING,
            'The render result for layout "{{ layoutId }}" carries no resolved-value index, but the format being served requires one.',
            ['layoutId' => $layoutId]
        );
    }

    /**
     * The 400 for a content request carrying `includes` or `excludes`. Field selection is not part of the
     * content-route contract, so the parameter is refused by name rather than stripped and served around.
     *
     * Deliberately absent from {@see CLIENT_DEFECT_CODES}: that list classifies defects in client-supplied
     * layout data, and diagnostics never sees this rejection.
     */
    public static function fieldSelectionNotSupported(string $parameter): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::FIELD_SELECTION_NOT_SUPPORTED,
            'Field selection is not supported by this route. Remove the "{{ parameter }}" parameter from the request.',
            ['parameter' => $parameter]
        );
    }

    public static function noFactoryCanHandle(string $path): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::NO_FACTORY_CAN_HANDLE,
            'No context factory can handle the request for path "{{ path }}"',
            ['path' => $path]
        );
    }

    public static function invalidEntityPath(string $entityType, string $path, string $expectedFormat): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_ENTITY_PATH,
            'Invalid {{ entityType }} path format: "{{ path }}". Expected format: {{ expectedFormat }}',
            [
                'entityType' => $entityType,
                'path' => $path,
                'expectedFormat' => $expectedFormat,
            ]
        );
    }

    public static function redistributeWithDottedPath(string $contextKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::REDISTRIBUTE_DOTTED_PATH,
            'Context key "{{ key }}" uses dot notation and cannot be redistributed. Only base keys support redistribution.',
            ['key' => $contextKey]
        );
    }

    public static function redistributeConflict(string $contextKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::REDISTRIBUTE_CONFLICT,
            'Context key "{{ key }}" has both redistribute:true and explicit providesContext. Use one or the other.',
            ['key' => $contextKey]
        );
    }

    /**
     * @codeCoverageIgnore
     */
    public static function rootScopeWithRedistribute(string $contextKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::ROOT_SCOPE_WITH_REDISTRIBUTE,
            'Context key "{{ key }}" has scope:root and redistribute:true. A root-scoped consumer does not relay; a descendant reaches root context with a root-scoped consumer of its own.',
            ['key' => $contextKey]
        );
    }

    public static function consumerAliasWithoutRedistribute(string $contextKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CONSUMER_ALIAS_WITHOUT_REDISTRIBUTE,
            'Context key "{{ key }}" has consumerAlias but redistribute is not true. consumerAlias requires redistribute:true.',
            ['key' => $contextKey]
        );
    }

    public static function contextPathNotResolvable(string $fullPath, string $elementId, ?string $reason = null): self
    {
        $message = 'Cannot resolve context path "{{ fullPath }}" for element "{{ elementId }}"';
        if ($reason !== null) {
            $message .= ': {{ reason }}';
        }

        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CONTEXT_PATH_NOT_RESOLVABLE,
            $message,
            ['fullPath' => $fullPath, 'elementId' => $elementId, 'reason' => $reason]
        );
    }

    public static function propertyAliasWithDotNotation(string $contextKey, string $propertyAlias): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PROPERTY_ALIAS_WITH_DOT_NOTATION,
            'Context key "{{ key }}" has propertyAlias "{{ alias }}" with dot notation. Property aliases must be simple property names without dots.',
            ['key' => $contextKey, 'alias' => $propertyAlias]
        );
    }

    public static function propertyAliasCollision(string $propertyKey, string $firstContext, string $secondContext): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PROPERTY_ALIAS_COLLISION,
            'Property key "{{ propertyKey }}" is used by both context "{{ firstContext }}" and "{{ secondContext }}". Each propertyAlias must be unique within an element.',
            ['propertyKey' => $propertyKey, 'firstContext' => $firstContext, 'secondContext' => $secondContext]
        );
    }

    /**
     * The 400 for two providers of one element that deliver to children under the same child-facing key.
     *
     * The child-facing key is the key the distributor matches children on: an authored provider's is
     * `distributionConfig->getConsumerAlias() ?? providerKey`, a redistribute consumer's derived provider's
     * is `consumerAlias ?? contextKey`. Two providers sharing it both deliver to the same children and the
     * later one silently wins by iteration order, so the serving path and the write gate reject the layout
     * instead.
     *
     * $first and $second name the colliding providers: the provider map key for an authored provider, the
     * consumer context key for a derived one.
     *
     * $elementId is the element that DECLARES both providers. It is carried as data only and has no
     * placeholder in the message: {@see LayoutDiagnostics::analyze()} reads it back to stamp the
     * violation with the declaring element rather than the element it happens to be looping over.
     */
    public static function providerDeliveryCollision(string $childKey, string $first, string $second, string $elementId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PROVIDER_DELIVERY_COLLISION,
            'Child-facing key "{{ childKey }}" is used by both "{{ first }}" and "{{ second }}". Each child-facing key must be unique within an element.',
            ['childKey' => $childKey, 'first' => $first, 'second' => $second, 'elementId' => $elementId]
        );
    }

    public static function missingExtendsAnnotation(string $loaderClass): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MISSING_EXTENDS_ANNOTATION,
            'Data loader "{{ loaderClass }}" is missing @extends AbstractContentDataLoader<T> annotation.',
            ['loaderClass' => $loaderClass]
        );
    }

    public static function unsupportedTypeNode(string $nodeClass): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::UNSUPPORTED_TYPE_NODE,
            'Unsupported type node "{{ nodeClass }}" in @extends annotation.',
            ['nodeClass' => $nodeClass]
        );
    }

    public static function unresolvableTypeClass(string $resolvedName, string $loaderClass): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::UNRESOLVABLE_TYPE_CLASS,
            'Resolved type "{{ resolvedName }}" in @extends annotation of "{{ loaderClass }}" is not a subclass of Struct.',
            ['resolvedName' => $resolvedName, 'loaderClass' => $loaderClass]
        );
    }

    public static function routesAlreadyLoaded(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ROUTES_ALREADY_LOADED,
            'Content system routes are already loaded.'
        );
    }

    public static function elementTypeDuplicate(string $name, string $existingSource, string $newSource): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::ELEMENT_TYPE_DUPLICATE,
            'Element type "{{ name }}" is already registered by "{{ existingSource }}", cannot register again from "{{ newSource }}"',
            ['name' => $name, 'existingSource' => $existingSource, 'newSource' => $newSource]
        );
    }

    public static function elementTypeLoadFailed(string $file, string $reason, ?\Throwable $previous = null): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ELEMENT_TYPE_LOAD_FAILED,
            'Failed to load element type from "{{ file }}": {{ reason }}',
            ['file' => $file, 'reason' => $reason],
            $previous
        );
    }

    public static function elementTypesInvalid(ConstraintViolationListInterface $violations): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::ELEMENT_TYPES_INVALID,
            'Element type validation failed: {{ reason }}',
            ['reason' => self::violationMessages($violations)]
        );
    }

    public static function elementTypeInvalidFilename(string $segment, string $file): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ELEMENT_TYPE_INVALID_FILENAME,
            'Invalid element type filename segment "{{ segment }}" in file "{{ file }}". Segments must match [a-z0-9]+(-[a-z0-9]+)*',
            ['segment' => $segment, 'file' => $file]
        );
    }

    public static function elementTypeNotFound(string $name): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::ELEMENT_TYPE_NOT_FOUND,
            'Element type "{{ name }}" not found',
            ['name' => $name]
        );
    }

    public static function layoutPresetDuplicate(string $id): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::LAYOUT_PRESET_DUPLICATE,
            'Layout preset "{{ id }}" is defined more than once.',
            ['id' => $id]
        );
    }

    public static function layoutPresetInvalidFilename(string $segment, string $file): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LAYOUT_PRESET_INVALID_FILENAME,
            'Invalid layout preset filename segment "{{ segment }}" in file "{{ file }}". Segments must match [a-z0-9]+(-[a-z0-9]+)*',
            ['segment' => $segment, 'file' => $file]
        );
    }

    public static function layoutPresetLoadFailed(string $file, string $reason, ?\Throwable $previous = null): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LAYOUT_PRESET_LOAD_FAILED,
            'Failed to load layout preset from "{{ file }}": {{ reason }}',
            ['file' => $file, 'reason' => $reason],
            $previous
        );
    }

    public static function layoutPresetNotFound(string $id): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::LAYOUT_PRESET_NOT_FOUND,
            'Layout preset "{{ id }}" not found',
            ['id' => $id]
        );
    }

    /**
     * @param list<string> $chain
     */
    public static function layoutPresetCircularReference(array $chain): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LAYOUT_PRESET_CIRCULAR_REFERENCE,
            'Layout preset "{{ id }}" has a circular reference: {{ chain }}',
            ['id' => $chain[0] ?? '', 'chain' => implode(' -> ', $chain)]
        );
    }

    /**
     * @param list<string> $path
     */
    public static function layoutPresetUnknownReference(string $reference, array $path): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LAYOUT_PRESET_UNKNOWN_REFERENCE,
            'Layout preset "{{ id }}" references unknown preset "{{ reference }}" via {{ chain }}',
            ['id' => $path[0] ?? '', 'reference' => $reference, 'chain' => implode(' -> ', [...$path, $reference])]
        );
    }

    public static function layoutPresetTooManyReferences(string $id, int $limit): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LAYOUT_PRESET_TOO_MANY_REFERENCES,
            'Layout preset "{{ id }}" reaches the limit of {{ limit }} nested presets',
            ['id' => $id, 'limit' => $limit]
        );
    }

    public static function layoutPresetsInvalid(ConstraintViolationListInterface $violations): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LAYOUT_PRESETS_INVALID,
            'Layout preset validation failed: {{ reason }}',
            ['reason' => self::violationMessages($violations)]
        );
    }

    public static function unknownEntityType(string $entityType): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::UNKNOWN_ENTITY_TYPE,
            'No content layout specification source can handle entity type "{{ entityType }}"',
            ['entityType' => $entityType]
        );
    }

    public static function unknownLoaderEntity(string $entityName): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::UNKNOWN_LOADER_ENTITY,
            'The entity loader cannot resolve a produced type for unknown entity "{{ entityName }}".',
            ['entityName' => $entityName]
        );
    }

    public static function entityTypeResolutionUnsupported(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ENTITY_TYPE_RESOLUTION_UNSUPPORTED,
            'resolveSpecificationDataForEntity() must only be called on a source whose supportsEntityType() returns true.'
        );
    }

    public static function invalidLayoutStructure(ConstraintViolationListInterface $violations): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_LAYOUT_STRUCTURE,
            'Invalid layout structure: {{ reason }}',
            ['reason' => self::violationMessages($violations)]
        );
    }

    public static function mutationTargetNotFound(string $elementId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_TARGET_NOT_FOUND,
            'Element "{{ elementId }}" was not found in the layout.',
            ['elementId' => $elementId]
        );
    }

    public static function mutationCycle(string $elementId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_CYCLE,
            'Cannot move element "{{ elementId }}" into itself or one of its descendants.',
            ['elementId' => $elementId]
        );
    }

    public static function mutationSlotRequired(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_SLOT_REQUIRED,
            'A slot must be supplied to place the element into a parent.'
        );
    }

    public static function mutationInvalidWrapTargets(string $reason): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_INVALID_WRAP_TARGETS,
            'Cannot wrap the given elements: {{ reason }}',
            ['reason' => $reason]
        );
    }

    /**
     * An edit would take an existing element that reads the current item out of its item source, or place new such
     * content outside every repeated slot. Like {@see mutationCycle()}, a structural mutation error.
     *
     * @param string|null $itemSource null for an element the edit adds to the tree
     * @param string|null $targetItemSource null when the edit places the element outside every repeated slot
     */
    public static function mutationItemBindingDetached(string $elementId, ?string $itemSource, ?string $targetItemSource): self
    {
        $target = $targetItemSource === null
            ? 'outside every repeated slot'
            : \sprintf('into a repeated slot whose current item is a "%s"', $targetItemSource);

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_ITEM_BINDING_DETACHED,
            'Element "{{ elementId }}" reads the current item of a repeated slot and cannot be placed {{ target }}.',
            ['elementId' => $elementId, 'itemSource' => $itemSource, 'targetItemSource' => $targetItemSource, 'target' => $target]
        );
    }

    public static function mutationUnknownType(string $type): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_UNKNOWN_TYPE,
            'Element type "{{ type }}" is not a registered element type.',
            ['type' => $type]
        );
    }

    /**
     * A mutation structural error like {@see mutationTargetNotFound()}, deliberately outside {@see CLIENT_DEFECT_CODES}.
     */
    public static function mutationPropertyUnknown(string $elementId, string $key): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_PROPERTY_UNKNOWN,
            'Property "{{ key }}" is not a primitive property declared by the type of element "{{ elementId }}".',
            ['elementId' => $elementId, 'key' => $key]
        );
    }

    /**
     * A mutation structural error like {@see mutationTargetNotFound()}, deliberately outside {@see CLIENT_DEFECT_CODES}.
     */
    public static function mutationPropertyConflict(string $elementId, string $key): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_PROPERTY_CONFLICT,
            'Property "{{ key }}" of element "{{ elementId }}" is both written and removed by the same update.',
            ['elementId' => $elementId, 'key' => $key]
        );
    }

    /**
     * A mutation structural error like {@see mutationTargetNotFound()}, deliberately outside {@see CLIENT_DEFECT_CODES}.
     */
    public static function mutationPropertyValueRejected(string $elementId, string $key, string $actualType): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_PROPERTY_VALUE_REJECTED,
            'Value for property "{{ key }}" of element "{{ elementId }}" does not match its declared type, but is {{ actualType }}.',
            ['elementId' => $elementId, 'key' => $key, 'actualType' => $actualType]
        );
    }

    /**
     * A mutation structural error like {@see mutationTargetNotFound()}, deliberately outside {@see CLIENT_DEFECT_CODES}.
     */
    public static function mutationPropertyLanguageKeyInvalid(string $elementId, string $key, string $languageKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_PROPERTY_LANGUAGE_KEY_INVALID,
            'Language key "{{ languageKey }}" of translatable property "{{ key }}" of element "{{ elementId }}" is not a language id in lowercase UUID hex.',
            ['elementId' => $elementId, 'key' => $key, 'languageKey' => $languageKey]
        );
    }

    /**
     * A mutation structural error like {@see mutationTargetNotFound()}, deliberately outside {@see CLIENT_DEFECT_CODES}.
     */
    public static function mutationPropertyNotTranslatable(string $elementId, string $key): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MUTATION_PROPERTY_NOT_TRANSLATABLE,
            'Property "{{ key }}" is not a translatable property declared by the type of element "{{ elementId }}".',
            ['elementId' => $elementId, 'key' => $key]
        );
    }

    /**
     * @param list<string> $privileges
     */
    public static function missingPrivileges(array $privileges): MissingPrivilegeException
    {
        return new MissingPrivilegeException($privileges);
    }

    public static function layoutLabelNotFound(string $labelId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::LAYOUT_LABEL_NOT_FOUND,
            'The label with the id "{{ labelId }}" does not exist.',
            ['labelId' => $labelId]
        );
    }

    /**
     * The 409 for a new layout whose name a layout has already, regardless of case and of the version.
     */
    public static function layoutNameNotUnique(string $name): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::LAYOUT_NAME_NOT_UNIQUE,
            'A layout with the name "{{ name }}" exists already.',
            ['name' => $name]
        );
    }

    public static function layoutLabelNameNotUnique(string $name): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::LAYOUT_LABEL_NAME_NOT_UNIQUE,
            'A label with the name "{{ name }}" exists already.',
            ['name' => $name]
        );
    }

    /**
     * The 404 for a saved view of the layout overview that does not exist, or that is the personal view of another
     * user: the caller must not learn that such a view exists.
     */
    public static function layoutOverviewViewNotFound(string $viewId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::LAYOUT_OVERVIEW_VIEW_NOT_FOUND,
            'Saved view "{{ viewId }}" of the layout overview was not found.',
            ['viewId' => $viewId]
        );
    }

    /**
     * The 403 for a change to a shared view of the layout overview by a user who did not create it.
     */
    public static function layoutOverviewViewNotOwned(string $viewId): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::LAYOUT_OVERVIEW_VIEW_NOT_OWNED,
            'Saved view "{{ viewId }}" of the layout overview can only be renamed, shared or deleted by the user who created it.',
            ['viewId' => $viewId]
        );
    }

    /**
     * The 403 for saving a view of the layout overview without a user, for example with an integration: a saved view
     * belongs to the user who created it.
     */
    public static function layoutOverviewViewRequiresUser(): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::LAYOUT_OVERVIEW_VIEW_REQUIRES_USER,
            'A saved view of the layout overview belongs to a user; this request is not made by a user.'
        );
    }

    /**
     * The 400 for a query of the layout overview with an id that is not a lower-case hexadecimal UUID, a page below 1
     * or a limit out of range. The overview route rejects such a request before; this guards a caller that builds the
     * query itself, so the loader never lists a different page or a list without a filter instead.
     */
    public static function invalidLayoutOverviewQuery(string $field, string $value): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_LAYOUT_OVERVIEW_QUERY,
            'The layout overview cannot list "{{ field }}" with the value "{{ value }}".',
            ['field' => $field, 'value' => $value]
        );
    }

    /**
     * The 409 for saving one more view of the layout overview when the user saved the most views a user may save.
     */
    public static function layoutOverviewViewLimitReached(int $limit): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::LAYOUT_OVERVIEW_VIEW_LIMIT_REACHED,
            'A user can save at most {{ limit }} views of the layout overview. Delete a view to save a new one.',
            ['limit' => $limit]
        );
    }

    /**
     * The 403 for sharing a view of the layout overview by a user who cannot change layouts: every user reads a shared
     * view, so only a user who can change layouts adds one. Such a user still saves personal views.
     */
    public static function layoutOverviewViewShareNotAllowed(): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED,
            'Only a user who can change layouts can share a view of the layout overview. Save the view as a personal view.'
        );
    }

    /**
     * The 409 for the delete of layouts that are the default of their kind, for all sales channels or for one: each
     * product or category without a layout of its own needs the default. The delete route of the Layout overview
     * throws it before it changes any row, and the default-layout gate on every delete of a layout, so a layout that
     * becomes a default while the route deletes it gets the same code.
     */
    public static function layoutIsDefault(string ...$layoutIds): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::LAYOUT_IS_DEFAULT,
            'Default content layouts cannot be deleted: "{{ layoutIds }}". Make a different layout the default first.',
            ['layoutIds' => implode(', ', $layoutIds)]
        );
    }

    /**
     * The 409 for the delete of a page whose number of landing pages that the delete removes is not the number the
     * caller confirmed: a different user assigned the page to a landing page, or removed it from one, in the meantime.
     */
    public static function layoutLandingPagesChanged(string $layoutId, int $expected, int $actual): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::LAYOUT_LANDING_PAGES_CHANGED,
            'The delete of the layout "{{ layoutId }}" removes {{ actual }} landing pages, not {{ expected }}. Confirm the delete again.',
            ['layoutId' => $layoutId, 'expected' => $expected, 'actual' => $actual]
        );
    }

    /**
     * The 400 for an assignment of products or categories to a layout that is no product or category template, for
     * example a page: shoppers open a page through its landing pages.
     */
    public static function layoutNotAssignable(string $layoutId, string $rootSource): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::LAYOUT_NOT_ASSIGNABLE,
            'Content layout "{{ layoutId }}" with the root source "{{ rootSource }}" is no product or category template, so nothing can be assigned to it.',
            ['layoutId' => $layoutId, 'rootSource' => $rootSource]
        );
    }

    /**
     * The 400 for a layout that is to become a default but is no product or category template, for example a page:
     * only the products and categories without a layout of their own use a default.
     */
    public static function layoutCannotBeDefault(string $layoutId, string $rootSource): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::LAYOUT_CANNOT_BE_DEFAULT,
            'Content layout "{{ layoutId }}" with the root source "{{ rootSource }}" is no product or category template, so it cannot be a default.',
            ['layoutId' => $layoutId, 'rootSource' => $rootSource]
        );
    }

    public static function layoutVersionConflict(string $layoutId): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::LAYOUT_VERSION_CONFLICT,
            'Content layout "{{ layoutId }}" was modified concurrently; the expected live revision or draft head no longer matches. Reload the layout or the draft and retry.',
            ['layoutId' => $layoutId]
        );
    }

    public static function missingRequestParameter(string $name): RoutingException
    {
        return RoutingException::missingRequestParameter($name);
    }

    /**
     * The 400 for a draft or revision id that is not a lower-case hex UUID, which no stored id can equal; reporting
     * it as a concurrency conflict would send the client into a retry that can never succeed.
     */
    public static function invalidRevisionId(string $field, string $value): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_REVISION_ID,
            '"{{ field }}" must be a lower-case hexadecimal UUID, "{{ value }}" given.',
            ['field' => $field, 'value' => $value]
        );
    }

    // Distinct from layoutNotFound() on purpose: this is the Admin mutation 404 for an unknown {layoutId}, while
    // layoutNotFound() is the Store-API render-time 500 for a layout that should exist but does not.
    public static function contentLayoutNotFound(string $layoutId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::CONTENT_LAYOUT_NOT_FOUND,
            'Content layout "{{ layoutId }}" was not found.',
            ['layoutId' => $layoutId]
        );
    }

    public static function contentLayoutDraftNotFound(string $layoutId, string $draftId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::CONTENT_LAYOUT_DRAFT_NOT_FOUND,
            'Content layout "{{ layoutId }}" has no draft "{{ draftId }}".',
            ['layoutId' => $layoutId, 'draftId' => $draftId]
        );
    }

    public static function contentLayoutRevisionNotFound(string $layoutId, string $revisionId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::CONTENT_LAYOUT_REVISION_NOT_FOUND,
            'Content layout "{{ layoutId }}" has no revision "{{ revisionId }}".',
            ['layoutId' => $layoutId, 'revisionId' => $revisionId]
        );
    }

    public static function layoutPublishConflict(string $layoutId, string $draftId, string $liveRevisionId): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::LAYOUT_PUBLISH_CONFLICT,
            'Content layout "{{ layoutId }}" went live as revision "{{ liveRevisionId }}" since draft "{{ draftId }}" was opened; publishing it would replace that state unseen. Open a new draft from the live revision.',
            ['layoutId' => $layoutId, 'draftId' => $draftId, 'liveRevisionId' => $liveRevisionId]
        );
    }

    public static function previewPayloadStoreFailed(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PREVIEW_PAYLOAD_STORE_FAILED,
            'Could not store the content preview payload.'
        );
    }

    /**
     * The server fault for a redeemed preview token whose stored envelope is not a preview request. The store
     * writes the envelope from an already-validated DTO and the mint request rejects everything the envelope
     * cannot hold, so a malformed hit is server-side state — cache corruption, or a DTO field-set change
     * deployed inside the five-minute TTL — and never something the redeeming caller sent. The redemption
     * route refuses it rather than substituting a default and rendering silently emptied data. A token that
     * addresses no entry is a separate case: `load()` answers `null` and the route reports a 404. The sibling
     * precedent for the status is {@see previewPayloadStoreFailed()}. Deliberately not in CLIENT_DEFECT_CODES:
     * that list is only for element-tree config defects the diagnostics kernel catches per element.
     */
    public static function previewPayloadInvalid(string $field, string $expectedType, string $actualType): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::PREVIEW_PAYLOAD_INVALID,
            'The stored preview payload field "{{ field }}" must be {{ expectedType }}, got {{ actualType }}.',
            ['field' => $field, 'expectedType' => $expectedType, 'actualType' => $actualType]
        );
    }

    /**
     * The client-facing 400 for an admin content request that carries a field its payload DTO does not declare
     * (e.g. the removed entityType/section, or a typo). The draft/mutation routes opt into strict request mapping,
     * and UnknownRequestFieldExceptionListener remaps the serializer's ExtraAttributesException to this so a stale
     * or mistyped field fails fast rather than being silently dropped.
     *
     * @param list<string> $fields
     */
    public static function unknownRequestField(array $fields): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::UNKNOWN_REQUEST_FIELD,
            'The request contains unknown field(s): {{ fields }}. This endpoint rejects fields it does not declare.',
            ['fields' => implode(', ', $fields)]
        );
    }

    // The client-facing 400 for a written root source that is not a member of the registry. Distinct from
    // rootSourceResolutionUnsupported(): membership is gated with this 400 before resolve()/sourceFor() is ever
    // reached, on both the create and edit content_layout write paths, and the diagnose/mutation routes.
    public static function unknownRootSource(string $rootSource): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::UNKNOWN_ROOT_SOURCE,
            'Unknown root source "{{ rootSource }}". It is not a registered root source.',
            ['rootSource' => $rootSource]
        );
    }

    // The internal 500 fail-hard when RootSourceRegistry::sourceFor()/resolve() is handed an id absent from
    // knownRootSources(). Not a client fault: every runtime caller gates membership first, so reaching this is a
    // programming error in a new, ungated caller.
    public static function rootSourceResolutionUnsupported(string $rootSource): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::ROOT_SOURCE_RESOLUTION_UNSUPPORTED,
            'Root source "{{ rootSource }}" is not registered and cannot be resolved. Validate membership via RootSourceRegistry::knownRootSources() before resolving.',
            ['rootSource' => $rootSource]
        );
    }

    // The "none" source resolves no layout and exposes no rendering path; RenderingSpecificationResolver gates on
    // supports()/supportsEntityType() (both false), so these methods are unreachable and fail hard if ever reached.
    public static function noneSourceNotRenderable(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::NONE_SOURCE_NOT_RENDERABLE,
            'The "none" root source resolves no layout and exposes no rendering path; this resolution method must never be called on it.'
        );
    }

    // The client-facing 400 when an entity/section, or a product/category default layout in system config, is bound to a
    // layout whose immutable root source is a different page kind. Assignment is a tree-blind type-match against rootSource.
    public static function rootSourceAssignmentMismatch(string $rootSource, string $assignmentType): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::ROOT_SOURCE_ASSIGNMENT_MISMATCH,
            'Cannot assign a "{{ assignmentType }}" entity to a content layout whose root source is "{{ rootSource }}".',
            ['rootSource' => $rootSource, 'assignmentType' => $assignmentType]
        );
    }

    // Mapping routes validate or load a bound source before applying the operation. An unbound tree here
    // indicates an invalid internal call, rather than a client input defect.
    public static function mappingRootSourceMissing(string $elementId, string $propertyKey): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MAPPING_ROOT_SOURCE_MISSING,
            'Mapping property "{{ propertyKey }}" on element "{{ elementId }}" requires a bound layout root source.',
            ['elementId' => $elementId, 'propertyKey' => $propertyKey],
        );
    }

    // The client-facing 400s of the data-mapping write gate. A mapping is a root- or item-scoped context consumer
    // whose consumer-map key names a declared property of the element's type, so each names a defect in a
    // stored mapping rather than in context wiring at large.

    /**
     * An item-scoped mapping outside every repeated slot: there is no current item to resolve it against. Rendering
     * omits such a mapping like an uncatalogued one.
     */
    public static function itemMappingOutsideRepeatedSlot(string $propertyKey, string $path): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::ITEM_MAPPING_OUTSIDE_REPEATED_SLOT,
            'Item mapping "{{ path }}" onto property "{{ propertyKey }}" is outside a repeated slot, so there is no current item to resolve it against.',
            ['propertyKey' => $propertyKey, 'path' => $path]
        );
    }

    // The declared property exists but its type did not opt in with `mappable: true`.
    public static function propertyNotMappable(string $component, string $propertyKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PROPERTY_NOT_MAPPABLE,
            'Property "{{ propertyKey }}" of element type "{{ component }}" is not mappable. Declare "mappable: true" on it to allow mapping it to dynamic data.',
            ['component' => $component, 'propertyKey' => $propertyKey]
        );
    }

    // The path is not in the mapping catalogue of the layout's root source. The catalogue is curated, so this
    // also rejects a path that would resolve but was never vouched for as safe to serve.
    public static function unknownMappingPath(string $path, string $rootSource): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::UNKNOWN_MAPPING_PATH,
            'Mapping path "{{ path }}" is not offered for root source "{{ rootSource }}".',
            ['path' => $path, 'rootSource' => $rootSource]
        );
    }

    // The path is not in the mapping catalogue of the item source of the repeated slot enclosing the element.
    // WHY: the parameter keeps the key `rootSource` of unknownMappingPath(), so a client reads both rejections alike.
    public static function unknownItemMappingPath(string $path, string $itemSource): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::UNKNOWN_MAPPING_PATH,
            'Mapping path "{{ path }}" is not offered for item source "{{ rootSource }}".',
            ['path' => $path, 'rootSource' => $itemSource]
        );
    }

    public static function invalidMappingSource(\Throwable $previous): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_MAPPING_SOURCE,
            'The mapping source must contain non-empty type and id strings, optional non-empty path, and an optional config object with no unknown fields.',
            [],
            $previous,
        );
    }

    // The catalogue offers the path, but its effective type cannot fill the declared property. Rendering
    // rechecks admission and rejects incompatible runtime values too.
    public static function mappingTypeMismatch(string $propertyKey, string $declaredType, string $valueType): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MAPPING_TYPE_MISMATCH,
            'Mapping onto property "{{ propertyKey }}" yields "{{ valueType }}", which does not satisfy its declared type "{{ declaredType }}".',
            ['propertyKey' => $propertyKey, 'declaredType' => $declaredType, 'valueType' => $valueType]
        );
    }

    public static function mappingContextTypeMismatch(string $path, string $contextType, string $expected): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MAPPING_CONTEXT_TYPE_MISMATCH,
            'Mapping path "{{ path }}" must use context type "{{ expected }}", got "{{ contextType }}".',
            ['path' => $path, 'contextType' => $contextType, 'expected' => $expected]
        );
    }

    // The validation factories of the INLINE mapping gate. An inline mapping is a `{{map:path}}` token inside an
    // `inlineMappable` string property, carrying no `acceptsContext` entry of its own, so whole-field mapping checks
    // cannot see one. Mapping admissibility faults use the shared `Mapping/MappingProblem` channel; a missing root
    // source is also reported through that channel by diagnostics.

    // The token's path is not in the mapping catalogue of the layout's root source. Rendering removes the token
    // without resolving it; the write error and diagnostics API tell the author why it is unavailable.
    public static function unknownInlineMappingPath(string $path, string $rootSource): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::UNKNOWN_INLINE_MAPPING_PATH,
            'Inline mapping path "{{ path }}" is not offered for root source "{{ rootSource }}".',
            ['path' => $path, 'rootSource' => $rootSource]
        );
    }

    // The inline item token's path is not in the mapping catalogue of the item source of the enclosing repeated slot.
    // WHY: the parameter keeps the key `rootSource` of unknownInlineMappingPath(), so a client reads both rejections alike.
    public static function unknownInlineItemMappingPath(string $path, string $itemSource): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::UNKNOWN_INLINE_MAPPING_PATH,
            'Inline mapping path "{{ path }}" is not offered for item source "{{ rootSource }}".',
            ['path' => $path, 'rootSource' => $itemSource]
        );
    }

    public static function malformedInlineMappingToken(string $path, string $propertyKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MALFORMED_INLINE_MAPPING_TOKEN,
            'Inline mapping path "{{ path }}" in property "{{ propertyKey }}" must include a member below its source, for example "{{map:product.name}}".',
            ['path' => $path, 'propertyKey' => $propertyKey]
        );
    }

    // The catalogue offers the path, but interpolation has to write the value into a string, and this candidate
    // yields something with no faithful text form — an entity or a collection.
    public static function inlineMappingValueNotStringifiable(string $path, string $valueType): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INLINE_MAPPING_VALUE_NOT_STRINGIFIABLE,
            'Inline mapping path "{{ path }}" yields "{{ valueType }}", which has no text representation. Inline mapping supports string, integer, number and boolean values.',
            ['path' => $path, 'valueType' => $valueType]
        );
    }

    // A token inside an HTML tag or inside a script, style, textarea or title element, rather than in text content.
    // A sanitized or escaped value is safe in text context only; in attribute context it can still terminate a
    // quoted attribute, and supporting that properly would mean HTML-aware interpolation rather than string
    // substitution.
    public static function inlineMappingTokenInMarkup(string $path, string $propertyKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INLINE_MAPPING_TOKEN_IN_MARKUP,
            'Inline mapping token "{{ path }}" in property "{{ propertyKey }}" sits inside HTML markup. Tokens are only supported in text content, not in tags, attributes, or script, style, textarea and title elements.',
            ['path' => $path, 'propertyKey' => $propertyKey]
        );
    }

    public static function inlineMappingRequiresRootSource(string $path, string $propertyKey): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INLINE_MAPPING_REQUIRES_ROOT_SOURCE,
            'Inline mapping path "{{ path }}" in property "{{ propertyKey }}" requires a layout with a bound root source.',
            ['path' => $path, 'propertyKey' => $propertyKey]
        );
    }

    // An inline mapping fault found in one entry of a translatable property's language map. It keeps the fault's
    // status, code and parameters and names the entry's language, because one property holds a text per language.
    public static function inlineMappingFaultInLanguageEntry(self $fault, string $languageId): self
    {
        // The fault's message is already rendered, so it is built without parameters: a second substitution pass
        // would rewrite authored path text that the first pass produced.
        $exception = new self(
            $fault->getStatusCode(),
            $fault->getErrorCode(),
            $fault->getMessage() . ' Found in the entry for language "' . $languageId . '".',
        );
        $exception->parameters = [...$fault->getParameters(), 'languageId' => $languageId];

        return $exception;
    }

    // Expansion budgets include authored literal text and sanitized or escaped source values. Exceeding the output
    // allowance is a render fault; the separate authored-input limit remains an input-validation 400.
    public static function inlineMappingExpansionTooLarge(int $maximumBytes, string $scope): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INLINE_MAPPING_EXPANSION_TOO_LARGE,
            'Inline mapping text exceeds the maximum expanded size of {{ maximumBytes }} bytes per {{ scope }}.',
            ['maximumBytes' => $maximumBytes, 'scope' => $scope]
        );
    }

    public static function inlineMappingInputTooLarge(int $maximumBytes): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INLINE_MAPPING_INPUT_TOO_LARGE,
            'Inline mapping text exceeds the maximum supported size of {{ maximumBytes }} bytes.',
            ['maximumBytes' => $maximumBytes]
        );
    }

    public static function inlineMappingParsingFailed(string $operation, string $reason): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INLINE_MAPPING_PARSING_FAILED,
            'Could not {{ operation }} inline mapping text: {{ reason }}.',
            ['operation' => $operation, 'reason' => $reason]
        );
    }

    /**
     * A provider offered an empty candidate key, or an undotted key without an explicit typed source.
     * Without that source, the constructor requires a dotted root-member path from which to infer one.
     * Only a provider implementation can cause this definition fault.
     */
    public static function invalidMappingCandidatePath(string $path): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_MAPPING_CANDIDATE_PATH,
            'Mapping candidate path "{{ path }}" must be non-empty. Without an explicit typed source, use a dotted root-member path, e.g. "category.name".',
            ['path' => $path]
        );
    }

    public static function mappingCandidatePathMismatch(string $path, string $sourceDisplayName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::MAPPING_CANDIDATE_PATH_MISMATCH,
            'Mapping candidate path "{{ path }}" must match its source display name "{{ sourceDisplayName }}".',
            ['path' => $path, 'sourceDisplayName' => $sourceDisplayName]
        );
    }

    public static function styleOptionDuplicate(string $name, string $existingSource, string $newSource): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::STYLE_OPTION_DUPLICATE,
            'Style option "{{ name }}" is already registered by "{{ existingSource }}", cannot register again from "{{ newSource }}"',
            ['name' => $name, 'existingSource' => $existingSource, 'newSource' => $newSource]
        );
    }

    public static function styleOptionLoadFailed(string $file, string $reason, ?\Throwable $previous = null): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::STYLE_OPTION_LOAD_FAILED,
            'Failed to load style option from "{{ file }}": {{ reason }}',
            ['file' => $file, 'reason' => $reason],
            $previous
        );
    }

    public static function styleOptionInvalidFilename(string $name, string $file): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::STYLE_OPTION_INVALID_FILENAME,
            'Invalid style option filename "{{ name }}" in file "{{ file }}". The option name must match [a-z0-9]+(-[a-z0-9]+)*',
            ['name' => $name, 'file' => $file]
        );
    }

    // The internal 500 fail-hard when StyleOptionConstraintDeriver is handed a value type whose primitive is not one
    // of StyleOptionValueType::PRIMITIVE_TYPES. Unreachable in practice: every registered option passes the DTO's
    // Choice/TypedStyleOption validation first, so reaching this is a programming error in a new, ungated caller.
    public static function unsupportedStyleValueType(string $type): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::UNSUPPORTED_STYLE_VALUE_TYPE,
            'Style option value type "{{ type }}" is not a supported primitive (string, integer, number, boolean).',
            ['type' => $type]
        );
    }

    public static function bindingSpecificationDuplicate(string $id, string $existingSource, string $newSource): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::BINDING_SPECIFICATION_DUPLICATE,
            'Binding specification "{{ id }}" is already registered by "{{ existingSource }}", cannot register again from "{{ newSource }}"',
            ['id' => $id, 'existingSource' => $existingSource, 'newSource' => $newSource]
        );
    }

    public static function bindingSpecificationLoadFailed(string $path, string $reason, ?\Throwable $previous = null): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::BINDING_SPECIFICATION_LOAD_FAILED,
            'Failed to load binding specification from "{{ path }}": {{ reason }}',
            ['path' => $path, 'reason' => $reason],
            $previous
        );
    }

    // The load-time 500 for a specification whose declared (or inline-implicit) type is not a registered element
    // type. The canonicalizer needs the type for every specification it processes (sugared or canonical), so an
    // unknown type is rejected here rather than deferred to TypeConsistentBindingSpecification. Deliberately not
    // in CLIENT_DEFECT_CODES: that list is only for element-tree config defects the diagnostics kernel catches, not
    // authored-artifact load errors (matching bindingSpecificationNotFound/bindingTypeMismatch).
    public static function bindingSpecificationUnknownType(string $id, string $type): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::BINDING_SPECIFICATION_UNKNOWN_TYPE,
            'Binding specification "{{ id }}" declares the unknown element type "{{ type }}".',
            ['id' => $id, 'type' => $type]
        );
    }

    // The load-time 500 for any sugar that cannot expand deterministically (unrecognized resolves shape, mixed
    // loader/source keys, ambiguous or zero eligible tier-A sources, ambiguous or zero entity-name derivation,
    // unknown tier-B config key). The reason carries the mechanical fix the author must apply. Also the write-time
    // 500 of AttributionReconciler for a binding whose scoped config values name different root-source sets.
    // Deliberately not in CLIENT_DEFECT_CODES, for the same reason as bindingSpecificationUnknownType.
    public static function bindingSpecificationCanonicalizationFailed(string $id, string $reason): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::BINDING_SPECIFICATION_CANONICALIZATION_FAILED,
            'Cannot canonicalize binding specification "{{ id }}": {{ reason }}',
            ['id' => $id, 'reason' => $reason]
        );
    }

    // The load-time 409 for an authored `bindings:` map key equal to its containing file's implicit type name.
    // That id is reserved for the type's synthesized default specification (DefaultBindingSpecificationSynthesizer),
    // so an authored entry cannot impersonate it or carry authored inputs. Applies unconditionally, whether or
    // not the file actually synthesizes a default.
    public static function bindingSpecificationReservedId(string $id, string $type, string $path): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::BINDING_SPECIFICATION_RESERVED_ID,
            'Binding specification id "{{ id }}" in "{{ path }}" is reserved for the synthesized default of element type "{{ type }}"; choose a different id.',
            ['id' => $id, 'type' => $type, 'path' => $path]
        );
    }

    // The client-facing 400 for a bind-element mutation whose bindingSpecificationId is not a registered
    // specification. The id is a request body value (not a path lookup), so this follows the same body-parameter
    // 400 convention as the other mutation structural errors (mutationTargetNotFound, mutationUnknownType), not
    // the 404 path-lookup convention of contentLayoutNotFound().
    public static function bindingSpecificationNotFound(string $bindingSpecificationId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::BINDING_SPECIFICATION_NOT_FOUND,
            'Binding specification "{{ bindingSpecificationId }}" was not found.',
            ['bindingSpecificationId' => $bindingSpecificationId]
        );
    }

    /**
     * A null element id means the element is not in the layout yet and has no id the client holds: InsertElement checks the type before it inserts.
     */
    public static function bindingTypeMismatch(string $bindingSpecificationId, string $specificationType, string $elementComponent, ?string $elementId): self
    {
        $element = $elementId === null
            ? 'the target element'
            : 'the target element "{{ elementId }}"';

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::BINDING_TYPE_MISMATCH,
            'Binding specification "{{ bindingSpecificationId }}" applies to type "{{ specificationType }}", but ' . $element . ' is of type "{{ elementComponent }}".',
            ['bindingSpecificationId' => $bindingSpecificationId, 'specificationType' => $specificationType, 'elementComponent' => $elementComponent, 'elementId' => $elementId]
        );
    }

    /**
     * The 409 for a type whose default set (byType(type) filtered by isDefault()) holds more than one
     * specification: the ops that fill-apply a type's default throw rather than pick one.
     *
     * @param list<string> $qualifiedIds
     */
    public static function bindingSpecificationDefaultAmbiguous(string $type, array $qualifiedIds): self
    {
        return new self(
            Response::HTTP_CONFLICT,
            self::BINDING_SPECIFICATION_DEFAULT_AMBIGUOUS,
            'Element type "{{ type }}" has more than one default binding specification ({{ qualifiedIds }}), but at most one specification may be default per type.',
            ['type' => $type, 'qualifiedIds' => implode(', ', $qualifiedIds)]
        );
    }

    /**
     * The 400 for applying a binding whose `!scoped` config value has no entry for the layout's root source, or onto
     * a layout with no root source. $elementId is the id the caller reports, null when the client knows no id (the
     * insert-element scaffold, whose id is minted by the server). A null root source gets its own message, because
     * `none` is the name of a real root source.
     *
     * Deliberately outside {@see CLIENT_DEFECT_CODES}: that list classifies defects in a stored or submitted layout,
     * while this is thrown only by {@see BindingApplicator} when a mutation applies a binding, and is answered to the
     * client as it is thrown.
     */
    public static function bindingRootSourceNotScoped(string $bindingSpecificationId, string $key, ?string $elementId, ?string $rootSource): self
    {
        $subject = $elementId === null
            ? 'Binding specification "{{ bindingSpecificationId }}" cannot wire key "{{ key }}"'
            : 'Binding specification "{{ bindingSpecificationId }}" cannot wire key "{{ key }}" of element "{{ elementId }}"';

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::BINDING_ROOT_SOURCE_NOT_SCOPED,
            $subject . ($rootSource === null
                ? ': its config is scoped by root source, but the layout has no root source.'
                : ': its config is scoped by root source, but carries no value for root source "{{ rootSource }}".'),
            ['bindingSpecificationId' => $bindingSpecificationId, 'key' => $key, 'elementId' => $elementId, 'rootSource' => $rootSource]
        );
    }

    /**
     * The internal 500 for a PCRE engine failure while tokenizing a box-spacing style value into its four
     * sides. Input-caused failures such as malformed UTF-8 and backtrack/recursion limits use
     * {@see boxSpacingInvalidValue()} instead. BoxSpacingNormalizer throws instead of substituting a
     * plausible-looking split, because a substituted split is indistinguishable from a real one and would be
     * stored as if it were the authored value.
     *
     * The value is identified by its byte length and a content fingerprint rather than echoed: the message
     * must stay bounded, and the very inputs that reach this path may not be valid UTF-8 to begin with.
     */
    public static function boxSpacingTokenizationFailed(string $operation, string $value, string $reason): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::BOX_SPACING_TOKENIZATION_FAILED,
            'Could not {{ operation }} a box-spacing value: {{ reason }}. Value length: {{ length }} bytes, fingerprint: {{ fingerprint }}.',
            [
                'operation' => $operation,
                'reason' => $reason,
                'length' => (string) \strlen($value),
                'fingerprint' => Hasher::hash($value),
            ]
        );
    }

    /**
     * A client-supplied box-spacing value exceeded a PCRE processing limit or was not valid UTF-8.
     * The value is identified by length and fingerprint instead of being echoed into the error response.
     */
    public static function boxSpacingInvalidValue(string $operation, string $value): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::BOX_SPACING_INVALID_VALUE,
            'Could not {{ operation }} the box-spacing value because it exceeds the supported input limits or has invalid encoding. Value length: {{ length }} bytes, fingerprint: {{ fingerprint }}.',
            [
                'operation' => $operation,
                'length' => (string) \strlen($value),
                'fingerprint' => Hasher::hash($value),
            ]
        );
    }

    /**
     * The write validator found no tree among the write's memo entries for the layout value a record stores. The
     * field serializer memoizes the tree behind every value it encodes for the layout column, keyed by the write's
     * `WriteContext` and that value, before the validation event fires, so the absence is a broken write-path
     * invariant rather than a defect in the caller's payload: falling back to a second decode here would validate
     * a tree other than the one being stored, and do it silently.
     */
    public static function layoutWriteMemoMissing(string $entityName, string $writePath): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::LAYOUT_WRITE_MEMO_MISSING,
            'The write memoized no layout tree for the layout value the "{{ entityName }}" record at "{{ writePath }}" stores.',
            ['entityName' => $entityName, 'writePath' => $writePath]
        );
    }

    // The assignment-mismatch write violation of an assignment validator: it rejects a content-layout assignment
    // whose bound layout's immutable root source is a different page kind. $assignmentType is the entity type or
    // section id the assignment binds; $propertyPath is the assignment's content_layout_id field path.
    public static function rootSourceAssignmentMismatchViolation(string $rootSource, string $assignmentType, string $propertyPath): ConstraintViolation
    {
        $exception = self::rootSourceAssignmentMismatch($rootSource, $assignmentType);

        return new ConstraintViolation(
            $exception->getMessage(),
            $exception->getMessage(),
            [],
            null,
            $propertyPath,
            $rootSource,
            null,
            $exception->getErrorCode(),
        );
    }

    // The layout column's write rejection, built the same way as the assignment-mismatch violation above and
    // wrapped for the DAL: the layout field serializer decodes the payload at the write boundary, and the
    // decode's defects are reported to the caller as a structured refusal of that payload rather than as an
    // unstructured 500. Most of them are the caller's input — an unknown key, a malformed container, a value
    // of the wrong type. Not all: CONFIG_SERIALIZER_NOT_REGISTERED, raised by DataLoaderConfigSerializerProvider
    // for a loader source with no registered serializer, signals a missing registration, an internal fault the
    // caller cannot have caused. It is reported here the same way regardless — it is already a CLIENT_DEFECT_CODE
    // and encode() has always wrapped it too, and telling the caller which loader source the tree named is more
    // use than a 500 either way. $defect is the decode failure, whose message and error code the violation
    // carries; $fieldKey is the written field, $value the payload it rejected, and $writePath the command's path
    // the DAL reports the violation under.
    public static function layoutWriteRejection(self $defect, string $fieldKey, mixed $value, string $writePath): WriteConstraintViolationException
    {
        $violation = new ConstraintViolation(
            $defect->getMessage(),
            $defect->getMessage(),
            [],
            null,
            '/' . $fieldKey,
            $value,
            null,
            $defect->getErrorCode(),
        );

        return new WriteConstraintViolationException(new ConstraintViolationList([$violation]), $writePath);
    }

    public static function layoutAdmissionRejection(ConstraintViolationList $violations, string $writePath): WriteConstraintViolationException
    {
        return new WriteConstraintViolationException($violations, $writePath);
    }

    public static function violationMessages(ConstraintViolationListInterface $violations): string
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
        }

        return implode('; ', $messages);
    }

    /**
     * An id the domain rule refused is the one id this class renders that can hold a control character, and
     * the message is written to logs as plain text — where a `\r` rewinds the line and hides the id it was
     * meant to name. JSON's escaping is borrowed rather than `addcslashes`, which leaves U+2028 and U+2029
     * untouched, and rather than plain `json_encode`, which would also mangle a legitimate `héro`.
     */
    private static function printableId(string $id): string
    {
        $encoded = json_encode($id, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        return $encoded === false ? $id : substr($encoded, 1, -1);
    }
}
