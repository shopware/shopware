<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentSystemException::class)]
class ContentSystemExceptionTest extends TestCase
{
    #[DataProvider('producesCorrectStatusAndErrorCodeProvider')]
    #[TestDox('produces correct status and error code for $_dataName')]
    public function testProducesCorrectStatusAndErrorCode(
        ContentSystemException $exception,
        int $expectedStatus,
        string $expectedErrorCode,
        string $expectedMessageFragment,
    ): void {
        static::assertSame($expectedStatus, $exception->getStatusCode());
        static::assertSame($expectedErrorCode, $exception->getErrorCode());
        static::assertStringContainsString($expectedMessageFragment, $exception->getMessage());
    }

    #[TestDox('rejects an item mapping onto an uncatalogued path under the unknown-path code, naming the item source')]
    public function testUnknownItemMappingPath(): void
    {
        $exception = ContentSystemException::unknownItemMappingPath('category.media', 'product');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ContentSystemException::UNKNOWN_MAPPING_PATH, $exception->getErrorCode());
        static::assertSame('Mapping path "category.media" is not offered for item source "product".', $exception->getMessage());
        static::assertSame(['path' => 'category.media', 'rootSource' => 'product'], $exception->getParameters());
    }

    #[TestDox('rejects an inline root token naming an uncatalogued path under the inline unknown-path code, naming the root source')]
    public function testUnknownInlineMappingPath(): void
    {
        $exception = ContentSystemException::unknownInlineMappingPath('category.internalNote', 'category');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ContentSystemException::UNKNOWN_INLINE_MAPPING_PATH, $exception->getErrorCode());
        static::assertSame('Inline mapping path "category.internalNote" is not offered for root source "category".', $exception->getMessage());
        static::assertSame(['path' => 'category.internalNote', 'rootSource' => 'category'], $exception->getParameters());
    }

    #[TestDox('rejects an inline item token naming an uncatalogued path under the inline unknown-path code, naming the item source')]
    public function testUnknownInlineItemMappingPath(): void
    {
        $exception = ContentSystemException::unknownInlineItemMappingPath('product.secret', 'product');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ContentSystemException::UNKNOWN_INLINE_MAPPING_PATH, $exception->getErrorCode());
        static::assertSame('Inline mapping path "product.secret" is not offered for item source "product".', $exception->getMessage());
        static::assertSame(['path' => 'product.secret', 'rootSource' => 'product'], $exception->getParameters());
    }

    #[TestDox('rejects an item mapping outside a repeated slot as a 400 naming the property and the path')]
    public function testItemMappingOutsideRepeatedSlot(): void
    {
        $exception = ContentSystemException::itemMappingOutsideRepeatedSlot('product', 'product.cover');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ContentSystemException::ITEM_MAPPING_OUTSIDE_REPEATED_SLOT, $exception->getErrorCode());
        static::assertSame(
            'Item mapping "product.cover" onto property "product" is outside a repeated slot, so there is no current item to resolve it against.',
            $exception->getMessage(),
        );
        static::assertFalse(ContentSystemException::isClientDefect($exception));
    }

    #[TestDox('rejects an edit taking an item binding out of its item source as a 400 naming the target')]
    public function testMutationItemBindingDetached(): void
    {
        $outside = ContentSystemException::mutationItemBindingDetached('card', 'product', null);

        static::assertSame(Response::HTTP_BAD_REQUEST, $outside->getStatusCode());
        static::assertSame(ContentSystemException::MUTATION_ITEM_BINDING_DETACHED, $outside->getErrorCode());
        static::assertSame(
            'Element "card" reads the current item of a repeated slot and cannot be placed outside every repeated slot.',
            $outside->getMessage(),
        );
        static::assertSame('product', $outside->getParameters()['itemSource']);
        static::assertNull($outside->getParameters()['targetItemSource']);
        static::assertFalse(ContentSystemException::isClientDefect($outside));

        $elsewhere = ContentSystemException::mutationItemBindingDetached('card', 'product', 'category');

        static::assertSame(
            'Element "card" reads the current item of a repeated slot and cannot be placed into a repeated slot whose current item is a "category".',
            $elsewhere->getMessage(),
        );
    }

    #[TestDox('renders the declared type and the actual shape into the whole translation-shape message')]
    public function testTranslationShapeInvalidRendersTheWholeMessage(): void
    {
        $exception = ContentSystemException::translationShapeInvalid('el-1', 'count', 'integer (translatable)', 'a map whose selected entry is string');

        static::assertSame(
            'Property "count" of element "el-1" is declared integer (translatable) and must hold a language map of its primitive, but holds a map whose selected entry is string.',
            $exception->getMessage()
        );
    }

    #[TestDox('keeps an inline mapping fault\'s status, code and parameters and names the language of its entry')]
    public function testInlineMappingFaultInLanguageEntryNamesTheLanguage(): void
    {
        $fault = ContentSystemException::malformedInlineMappingToken('product', 'text');

        $exception = ContentSystemException::inlineMappingFaultInLanguageEntry($fault, 'language-german');

        static::assertSame($fault->getStatusCode(), $exception->getStatusCode());
        static::assertSame(ContentSystemException::MALFORMED_INLINE_MAPPING_TOKEN, $exception->getErrorCode());
        static::assertSame(['path' => 'product', 'propertyKey' => 'text', 'languageId' => 'language-german'], $exception->getParameters());
        static::assertSame(
            'Inline mapping path "product" in property "text" must include a member below its source, for example "{{map:product.name}}". Found in the entry for language "language-german".',
            $exception->getMessage(),
        );
    }

    #[TestDox('appends the language to the fault\'s rendered message without rendering that message a second time')]
    public function testInlineMappingFaultInLanguageEntryKeepsTheRenderedMessageVerbatim(): void
    {
        // A malformed path may hold "$0", which the placeholder substitution reads as a back reference, so a
        // second rendering pass would change the already rendered message.
        $fault = ContentSystemException::malformedInlineMappingToken('$0$0', 'text');

        $exception = ContentSystemException::inlineMappingFaultInLanguageEntry($fault, 'language-german');

        static::assertSame(
            $fault->getMessage() . ' Found in the entry for language "language-german".',
            $exception->getMessage(),
        );
    }

    /**
     * @param \Closure(ConstraintViolationList): ContentSystemException $factory
     */
    #[DataProvider('definitionValidationFailureProvider')]
    #[TestDox('classifies $_dataName')]
    public function testDefinitionValidationFailureClassification(
        \Closure $factory,
        int $expectedStatus,
        string $expectedErrorCode,
    ): void {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('must not be blank', null, [], null, 'definitions[first].label', null),
            new ConstraintViolation('is invalid', null, [], null, 'definitions[second].type', null),
        ]);

        $exception = $factory($violations);

        static::assertSame($expectedStatus, $exception->getStatusCode());
        static::assertSame($expectedErrorCode, $exception->getErrorCode());
        static::assertStringContainsString(
            'definitions[first].label: must not be blank; definitions[second].type: is invalid',
            $exception->getMessage(),
        );
    }

    #[DataProvider('classifiesClientDefectProvider')]
    #[TestDox('classifies $_dataName')]
    public function testIsClientDefect(\Throwable $exception, bool $isClientDefect): void
    {
        static::assertSame($isClientDefect, ContentSystemException::isClientDefect($exception));
    }

    /**
     * The expected side is spelled as the literal wire strings rather than as the class constants the catalogue
     * itself is built from. Reading both sides off the same constants would make the assertion self-referential:
     * renaming a code's value would keep it green while breaking the error-code contract clients match on.
     */
    #[TestDox('pins the catalogue of client-defect error codes')]
    public function testClientDefectCodes(): void
    {
        $expected = [
            'CONTENT_SYSTEM__DATA_LOADER_NOT_REGISTERED',
            'CONTENT_SYSTEM__CONFIG_SERIALIZER_NOT_REGISTERED',
            'CONTENT_SYSTEM__UNKNOWN_LOADER_ENTITY',
            'CONTENT_SYSTEM__INVALID_FIELD_VALUE_TYPE',
            'CONTENT_SYSTEM__INVALID_FIELD_VALUE_RANGE',
            'CONTENT_SYSTEM__CONSUMER_ALIAS_WITHOUT_REDISTRIBUTE',
            'CONTENT_SYSTEM__PROPERTY_ALIAS_WITH_DOT_NOTATION',
            'CONTENT_SYSTEM__PROPERTY_ALIAS_COLLISION',
            'CONTENT_SYSTEM__REDISTRIBUTE_DOTTED_PATH',
            'CONTENT_SYSTEM__REDISTRIBUTE_CONFLICT',
            'CONTENT_SYSTEM__ROOT_SCOPE_WITH_REDISTRIBUTE',
            'CONTENT_SYSTEM__PROVIDER_DELIVERY_COLLISION',
            'CONTENT_SYSTEM__INVALID_MAP_KEY',
            'CONTENT_SYSTEM__INVALID_ELEMENT_ID',
            'CONTENT_SYSTEM__BOX_SPACING_INVALID_VALUE',
        ];

        $actual = ContentSystemException::CLIENT_DEFECT_CODES;
        sort($expected);
        sort($actual);

        static::assertSame($expected, $actual);
    }

    #[DataProvider('bindingRootSourceNotScopedParametersProvider')]
    #[TestDox('carries $_dataName in the binding-root-source-not-scoped parameters')]
    public function testBindingRootSourceNotScopedCarriesItsArgumentsAsParameters(?string $elementId, ?string $rootSource): void
    {
        $exception = ContentSystemException::bindingRootSourceNotScoped('core:Sw:Navigation:Breadcrumb', 'breadcrumb', $elementId, $rootSource);

        static::assertSame(
            ['bindingSpecificationId' => 'core:Sw:Navigation:Breadcrumb', 'key' => 'breadcrumb', 'elementId' => $elementId, 'rootSource' => $rootSource],
            $exception->getParameters()
        );
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function bindingRootSourceNotScopedParametersProvider(): iterable
    {
        yield 'an absent root source as null' => ['crumb-1', null];
        yield 'a named root source verbatim' => ['crumb-1', 'none'];
        yield 'an absent element as null' => [null, 'none'];
    }

    #[DataProvider('configSerializerMessageFormProvider')]
    #[TestDox('formats the message for $_dataName')]
    public function testConfigSerializerNotRegisteredMessageForm(string $source, ?string $elementId, string $expectedMessage): void
    {
        $exception = ContentSystemException::configSerializerNotRegistered($source, $elementId);

        static::assertSame($expectedMessage, $exception->getMessage());
        static::assertSame(ContentSystemException::CONFIG_SERIALIZER_NOT_REGISTERED, $exception->getErrorCode());
        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
    }

    /**
     * The id that reaches this factory is the one that failed the domain rule, so it can hold a control
     * character — and the message is written to logs as plain text, where a raw `\r` hides everything
     * before it. The reason is irrelevant here; only the rendering of the id is under test.
     */
    #[DataProvider('printableIdProvider')]
    #[TestDox('renders $_dataName without corrupting the message')]
    public function testInvalidElementIdRendersAPrintableId(string $id, string $expectedId): void
    {
        $exception = ContentSystemException::invalidElementId($id, 'reads as an integer');

        static::assertSame(
            \sprintf('Element id "%s" is not accepted: it reads as an integer.', $expectedId),
            $exception->getMessage()
        );
        static::assertSame($expectedId, $exception->getParameters()['id']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function printableIdProvider(): iterable
    {
        yield 'an ordinary id, unchanged' => ['hero', 'hero'];

        yield 'a non-ASCII id, left intact rather than escaped to \u00e9' => ['héro', 'héro'];

        yield 'a carriage return, which would otherwise rewind the log line' => ["hero\rfoot", 'hero\\rfoot'];

        yield 'a line feed' => ["hero\nfoot", 'hero\\nfoot'];

        yield 'a line separator, which addcslashes would have missed' => ["hero\u{2028}", 'hero\\u2028'];

        yield 'an embedded quote, kept balanced' => ['"hero"', '\\"hero\\"'];

        yield 'an invalid UTF-8 id, returned as-is because it cannot be JSON-escaped' => ["hero\xFF", "hero\xFF"];
    }

    #[TestDox('names the target element in the type-mismatch message and parameters, and omits it when the element does not exist yet')]
    public function testBindingTypeMismatchMessageForms(): void
    {
        $named = ContentSystemException::bindingTypeMismatch('spec-1', 'Sw:Media:Image', 'Sw:Product', 'el-1');
        $unnamed = ContentSystemException::bindingTypeMismatch('spec-1', 'Sw:Media:Image', 'Sw:Product', null);

        static::assertSame(
            'Binding specification "spec-1" applies to type "Sw:Media:Image", but the target element "el-1" is of type "Sw:Product".',
            $named->getMessage()
        );
        static::assertSame(
            ['bindingSpecificationId' => 'spec-1', 'specificationType' => 'Sw:Media:Image', 'elementComponent' => 'Sw:Product', 'elementId' => 'el-1'],
            $named->getParameters()
        );
        static::assertSame(
            'Binding specification "spec-1" applies to type "Sw:Media:Image", but the target element is of type "Sw:Product".',
            $unnamed->getMessage()
        );
        static::assertSame(
            ['bindingSpecificationId' => 'spec-1', 'specificationType' => 'Sw:Media:Image', 'elementComponent' => 'Sw:Product', 'elementId' => null],
            $unnamed->getParameters()
        );
    }

    #[TestDox('propagates previous throwable when loading element type fails')]
    public function testPreservesPreviousThrowableOnLoadFailed(): void
    {
        $previous = new \RuntimeException('parse error');
        $e = ContentSystemException::elementTypeLoadFailed('test.yaml', 'invalid syntax', $previous);

        static::assertSame($previous, $e->getPrevious());
    }

    #[TestDox('propagates previous throwable when a data loader config is invalid')]
    public function testPreservesPreviousThrowableOnInvalidLoaderConfig(): void
    {
        $previous = new \RuntimeException('rootId expected non-empty string, got integer');
        $e = ContentSystemException::invalidLoaderConfig('navigation', $previous);

        static::assertSame($previous, $e->getPrevious());
    }

    #[TestDox('builds the assignment mismatch violation from the mismatch exception')]
    public function testRootSourceAssignmentMismatchViolation(): void
    {
        $violation = ContentSystemException::rootSourceAssignmentMismatchViolation('product_detail', 'category', '/0/contentLayoutId');

        static::assertSame(
            'Cannot assign a "category" entity to a content layout whose root source is "product_detail".',
            $violation->getMessage()
        );
        static::assertSame(
            'Cannot assign a "category" entity to a content layout whose root source is "product_detail".',
            $violation->getMessageTemplate()
        );
        static::assertSame([], $violation->getParameters());
        static::assertNull($violation->getRoot());
        static::assertSame('/0/contentLayoutId', $violation->getPropertyPath());
        static::assertSame('product_detail', $violation->getInvalidValue());
        static::assertSame('CONTENT_SYSTEM__ROOT_SOURCE_ASSIGNMENT_MISMATCH', $violation->getCode());
    }

    #[TestDox('wraps a decode defect into a single-violation layout write rejection')]
    public function testLayoutWriteRejection(): void
    {
        $defect = ContentSystemException::invalidElementId('12', 'reads as an integer');
        $rejectedValue = [['id' => '12', 'type' => 'Sw:Text']];

        $rejection = ContentSystemException::layoutWriteRejection($defect, 'layout', $rejectedValue, '/0/layout');

        static::assertSame('/0/layout', $rejection->getPath());
        static::assertSame(Response::HTTP_BAD_REQUEST, $rejection->getStatusCode());
        static::assertSame('FRAMEWORK__WRITE_CONSTRAINT_VIOLATION', $rejection->getErrorCode());
        static::assertCount(1, $rejection->getViolations());

        $violation = $rejection->getViolations()->get(0);
        static::assertInstanceOf(ConstraintViolation::class, $violation);
        static::assertSame('Element id "12" is not accepted: it reads as an integer.', $violation->getMessage());
        static::assertSame('Element id "12" is not accepted: it reads as an integer.', $violation->getMessageTemplate());
        static::assertSame([], $violation->getParameters());
        static::assertNull($violation->getRoot());
        static::assertSame('/layout', $violation->getPropertyPath());
        static::assertSame($rejectedValue, $violation->getInvalidValue());
        static::assertSame('CONTENT_SYSTEM__INVALID_ELEMENT_ID', $violation->getCode());
    }

    #[TestDox('rejects an admitted tree with its violations under the write path it is given')]
    public function testLayoutAdmissionRejection(): void
    {
        $violations = new ConstraintViolationList([new ConstraintViolation('bad option', null, [], null, '/layout/0/style/gap', 'x')]);

        $rejection = ContentSystemException::layoutAdmissionRejection($violations, '/7');

        static::assertSame('/7', $rejection->getPath());
        static::assertSame($violations, $rejection->getViolations());
        static::assertSame(Response::HTTP_BAD_REQUEST, $rejection->getStatusCode());
    }

    #[TestDox('builds a 403 missing-privilege exception that lists the missing privilege')]
    public function testMissingPrivileges(): void
    {
        $exception = ContentSystemException::missingPrivileges(['content_layout:translate']);

        static::assertSame(Response::HTTP_FORBIDDEN, $exception->getStatusCode());
        static::assertSame('FRAMEWORK__MISSING_PRIVILEGE_ERROR', $exception->getErrorCode());
        static::assertSame(
            '{"message":"Missing privilege","missingPrivileges":["content_layout:translate"]}',
            $exception->getMessage(),
        );
    }

    /**
     * @return iterable<string, array{\Throwable, bool}>
     */
    public static function classifiesClientDefectProvider(): iterable
    {
        // A code in the catalogue is reachable from the layout decode path (dataRequirements / acceptsContext),
        // so a client typo must become an invalid_config diagnostic, not a 500 that aborts the write. The exact
        // catalogue membership is pinned by a separate test.
        yield 'a code in the client-defect catalogue as a client defect' => [ContentSystemException::unknownLoaderEntity('prodct'), true];
        // A code outside the catalogue is an internal fault that must propagate, never relabelled as the client's mistake.
        yield 'a code outside the client-defect catalogue as an internal fault' => [ContentSystemException::invalidFieldType('A', 'B'), false];
        // A served layout is stored data, not client input, so a corrupt forest is an internal fault.
        yield 'a duplicate element id as an internal fault' => [ContentSystemException::duplicateElementId('repeated-id'), false];
        // Every client-supplied path rejects a non-map value on a translatable property before serving, so a
        // value reaching language reduction with one is an internal fault on the same argument.
        yield 'an invalid translation shape as an internal fault' => [ContentSystemException::translationShapeInvalid('el-1', 'text', 'string (translatable)', 'string'), false];
        yield 'an inline expansion resource limit as an internal fault' => [ContentSystemException::inlineMappingExpansionTooLarge(1048576, 'property'), false];
        yield 'an unbound internal mapping operation as an internal fault' => [ContentSystemException::mappingRootSourceMissing('element-1', 'text'), false];
        // The two halves of the split: an HTTP 500 that is nonetheless a client defect, so the strict draft
        // decode turns it into a 400 and the lintable one collects it as a 200 violation, while the
        // stored-column read keeps the fault status.
        yield 'an invalid element id as a client defect despite its 500' => [ContentSystemException::invalidElementId('12', 'reads as an integer'), true];
        yield 'a box-spacing input failure as a client defect' => [ContentSystemException::boxSpacingInvalidValue('trim', 'x'), true];
        yield 'a binding root source not scoped as an internal fault' => [ContentSystemException::bindingRootSourceNotScoped('core:Sw:Navigation:Breadcrumb', 'breadcrumb', 'crumb-1', 'none'), false];
        // Only a content-system exception can be a client defect, whatever its message says.
        yield 'a non content-system throwable as an internal fault' => [new \RuntimeException('boom'), false];
    }

    /**
     * @return iterable<string, array{\Closure(ConstraintViolationList): ContentSystemException, int, string}>
     */
    public static function definitionValidationFailureProvider(): iterable
    {
        yield 'an element-type request validation failure as a client error' => [
            static fn (ConstraintViolationList $violations): ContentSystemException => ContentSystemException::elementTypesInvalid($violations),
            Response::HTTP_BAD_REQUEST,
            ContentSystemException::ELEMENT_TYPES_INVALID,
        ];

        yield 'a preset load validation failure as a server error' => [
            static fn (ConstraintViolationList $violations): ContentSystemException => ContentSystemException::layoutPresetsInvalid($violations),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            ContentSystemException::LAYOUT_PRESETS_INVALID,
        ];

        yield 'an element-type load validation failure as a server error' => [
            static fn (ConstraintViolationList $violations): ContentSystemException => ContentSystemException::elementTypeLoadFailed('test definitions', ContentSystemException::violationMessages($violations)),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            ContentSystemException::ELEMENT_TYPE_LOAD_FAILED,
        ];

        yield 'a style-option load validation failure as a server error' => [
            static fn (ConstraintViolationList $violations): ContentSystemException => ContentSystemException::styleOptionLoadFailed('test definitions', ContentSystemException::violationMessages($violations)),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            ContentSystemException::STYLE_OPTION_LOAD_FAILED,
        ];

        yield 'a binding load validation failure as a server error' => [
            static fn (ConstraintViolationList $violations): ContentSystemException => ContentSystemException::bindingSpecificationLoadFailed('test definitions', ContentSystemException::violationMessages($violations)),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            ContentSystemException::BINDING_SPECIFICATION_LOAD_FAILED,
        ];
    }

    /**
     * @return iterable<string, array{ContentSystemException, int, string, string}>
     */
    public static function producesCorrectStatusAndErrorCodeProvider(): iterable
    {
        yield 'an unbound internal mapping operation' => [
            ContentSystemException::mappingRootSourceMissing('element-1', 'text'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__MAPPING_ROOT_SOURCE_MISSING',
            'Mapping property "text" on element "element-1" requires a bound layout root source.',
        ];

        yield 'inline expansion limit is a render fault' => [
            ContentSystemException::inlineMappingExpansionTooLarge(1048576, 'property'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INLINE_MAPPING_EXPANSION_TOO_LARGE',
            '1048576 bytes per property',
        ];

        yield 'inline input limit remains a validation failure' => [
            ContentSystemException::inlineMappingInputTooLarge(262144),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__INLINE_MAPPING_INPUT_TOO_LARGE',
            '262144 bytes',
        ];

        yield 'inline token scan failure is a server fault' => [
            ContentSystemException::inlineMappingParsingFailed('scan tokens in', 'Backtrack limit exhausted'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INLINE_MAPPING_PARSING_FAILED',
            'Could not scan tokens in inline mapping text: Backtrack limit exhausted.',
        ];

        yield 'inline path validation failure is a server fault' => [
            ContentSystemException::inlineMappingParsingFailed('validate a path in', 'Backtrack limit exhausted'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INLINE_MAPPING_PARSING_FAILED',
            'Could not validate a path in inline mapping text: Backtrack limit exhausted.',
        ];

        yield 'box-spacing input limit' => [
            ContentSystemException::boxSpacingInvalidValue('trim', 'x'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__BOX_SPACING_INVALID_VALUE',
            'exceeds the supported input limits',
        ];

        yield 'box-spacing engine failure' => [
            ContentSystemException::boxSpacingTokenizationFailed('split', 'x', 'Internal error'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__BOX_SPACING_TOKENIZATION_FAILED',
            'Could not split a box-spacing value',
        ];

        yield 'style filename' => [
            ContentSystemException::styleOptionInvalidFilename('Bad', 'Bad.yaml'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__STYLE_OPTION_INVALID_FILENAME',
            'Bad',
        ];

        yield 'preset filename' => [
            ContentSystemException::layoutPresetInvalidFilename('Bad', 'Bad.yaml'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__LAYOUT_PRESET_INVALID_FILENAME',
            'Bad',
        ];

        yield 'unknown binding type' => [
            ContentSystemException::bindingSpecificationUnknownType('binding', 'Unknown'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__BINDING_SPECIFICATION_UNKNOWN_TYPE',
            'Unknown',
        ];

        yield 'binding canonicalization' => [
            ContentSystemException::bindingSpecificationCanonicalizationFailed('binding', 'invalid sugar'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__BINDING_SPECIFICATION_CANONICALIZATION_FAILED',
            'invalid sugar',
        ];

        yield 'data loader not registered' => [
            ContentSystemException::dataLoaderNotRegistered('product', 'Sw:Product:Card', 'elem-1'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__DATA_LOADER_NOT_REGISTERED',
            'product',
        ];

        // 500 while still a client-defect code, the split invalidFieldValueType and invalidMapKey take: the
        // DAL write wraps it into an unconditional 400 and the draft routes answer 400 or 200 by catalogue
        // membership, so the one path where this status IS the response is the stored-column read.
        yield 'invalid element id' => [
            ContentSystemException::invalidElementId('12', 'reads as an integer'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INVALID_ELEMENT_ID',
            '12',
        ];

        // An element-definition wiring defect the client authored and can correct, so a 400 like its five
        // siblings rather than the 500 the two rows above take.
        yield 'root scope with redistribute' => [
            ContentSystemException::rootScopeWithRedistribute('product'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__ROOT_SCOPE_WITH_REDISTRIBUTE',
            'product',
        ];

        yield 'preview payload invalid' => [
            ContentSystemException::previewPayloadInvalid('layout', 'array', 'string'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__PREVIEW_PAYLOAD_INVALID',
            'layout',
        ];

        yield 'invalid field type' => [
            ContentSystemException::invalidFieldType('StringField', 'IntField'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INVALID_FIELD_TYPE',
            'StringField',
        ];

        yield 'invalid field value type' => [
            ContentSystemException::invalidFieldValueType('count', 'int', 'string'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INVALID_FIELD_VALUE_TYPE',
            'count',
        ];

        yield 'invalid loader config' => [
            ContentSystemException::invalidLoaderConfig('navigation', new \RuntimeException('rootId expected non-empty string, got integer')),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INVALID_FIELD_VALUE_TYPE',
            'navigation',
        ];

        yield 'invalid map key' => [
            ContentSystemException::invalidMapKey('ConfigMap', 'integer'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INVALID_MAP_KEY',
            'ConfigMap',
        ];

        yield 'invalid map value' => [
            ContentSystemException::invalidMapValue('ConfigMap', 'foo', 'string', 'array'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INVALID_MAP_VALUE',
            'foo',
        ];

        yield 'duplicate element id' => [
            ContentSystemException::duplicateElementId('repeated-id'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__DUPLICATE_ELEMENT_ID',
            'repeated-id',
        ];

        yield 'invalid translation shape' => [
            ContentSystemException::translationShapeInvalid('el-1', 'text', 'integer (translatable)', 'a map whose selected entry is string'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__TRANSLATION_SHAPE_INVALID',
            'Property "text" of element "el-1" is declared integer (translatable) and must hold a language map of its primitive, but holds a map whose selected entry is string.',
        ];

        yield 'layout assignment not found' => [
            ContentSystemException::layoutAssignmentNotFound('product', 'prod-1', 'sc-1'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__LAYOUT_ASSIGNMENT_NOT_FOUND',
            'prod-1',
        ];

        yield 'layout not found' => [
            ContentSystemException::layoutNotFound('layout-1'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__LAYOUT_NOT_FOUND',
            'layout-1',
        ];

        yield 'element not found' => [
            ContentSystemException::elementNotFound('elem-1'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__ELEMENT_NOT_FOUND',
            'elem-1',
        ];

        yield 'no factory can handle' => [
            ContentSystemException::noFactoryCanHandle('/store-api/content/unknown'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__NO_FACTORY_CAN_HANDLE',
            '/store-api/content/unknown',
        ];

        yield 'invalid entity path' => [
            ContentSystemException::invalidEntityPath('product', 'bad//path', 'entity/id'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__INVALID_ENTITY_PATH',
            'bad//path',
        ];

        yield 'redistribute with dotted path' => [
            ContentSystemException::redistributeWithDottedPath('parent.child'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__REDISTRIBUTE_DOTTED_PATH',
            'parent.child',
        ];

        yield 'redistribute conflict' => [
            ContentSystemException::redistributeConflict('myKey'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__REDISTRIBUTE_CONFLICT',
            'redistribute:true and explicit providesContext',
        ];

        yield 'consumer alias without redistribute' => [
            ContentSystemException::consumerAliasWithoutRedistribute('myKey'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__CONSUMER_ALIAS_WITHOUT_REDISTRIBUTE',
            'has consumerAlias but redistribute is not true',
        ];

        yield 'contextPathNotResolvable without reason' => [
            ContentSystemException::contextPathNotResolvable('product.name', 'elem-1'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__CONTEXT_PATH_NOT_RESOLVABLE',
            'product.name',
        ];

        yield 'contextPathNotResolvable with reason' => [
            ContentSystemException::contextPathNotResolvable('product.name', 'elem-1', 'missing provider'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__CONTEXT_PATH_NOT_RESOLVABLE',
            'missing provider',
        ];

        yield 'property alias with dot notation' => [
            ContentSystemException::propertyAliasWithDotNotation('myKey', 'parent.child'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__PROPERTY_ALIAS_WITH_DOT_NOTATION',
            'has propertyAlias "parent.child" with dot notation',
        ];

        yield 'property alias collision' => [
            ContentSystemException::propertyAliasCollision('name', 'ctx1', 'ctx2'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__PROPERTY_ALIAS_COLLISION',
            'Each propertyAlias must be unique within an element',
        ];

        yield 'provider delivery collision' => [
            ContentSystemException::providerDeliveryCollision('item', 'product', 'category', 'el-1'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__PROVIDER_DELIVERY_COLLISION',
            'Each child-facing key must be unique within an element',
        ];

        yield 'missing extends annotation' => [
            ContentSystemException::missingExtendsAnnotation('App\Loader\MyLoader'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__MISSING_EXTENDS_ANNOTATION',
            'App\Loader\MyLoader',
        ];

        yield 'unsupported type node' => [
            ContentSystemException::unsupportedTypeNode('UnionTypeNode'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__UNSUPPORTED_TYPE_NODE',
            'UnionTypeNode',
        ];

        yield 'unresolvable type class' => [
            ContentSystemException::unresolvableTypeClass('SomeClass', 'App\Loader\MyLoader'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__UNRESOLVABLE_TYPE_CLASS',
            'SomeClass',
        ];

        yield 'routes already loaded' => [
            ContentSystemException::routesAlreadyLoaded(),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__ROUTES_ALREADY_LOADED',
            'already loaded',
        ];

        yield 'element type load failed' => [
            ContentSystemException::elementTypeLoadFailed('test.yaml', 'invalid syntax'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__ELEMENT_TYPE_LOAD_FAILED',
            'test.yaml',
        ];

        yield 'element type duplicate' => [
            ContentSystemException::elementTypeDuplicate('Sw:Product:Card', 'core', 'MyPlugin'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__ELEMENT_TYPE_DUPLICATE',
            'Sw:Product:Card',
        ];

        yield 'element type invalid filename' => [
            ContentSystemException::elementTypeInvalidFilename('bad segment', 'path/to/file.yaml'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__ELEMENT_TYPE_INVALID_FILENAME',
            'bad segment',
        ];

        yield 'element type not found' => [
            ContentSystemException::elementTypeNotFound('Sw:Unknown:Type'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__ELEMENT_TYPE_NOT_FOUND',
            'Sw:Unknown:Type',
        ];

        yield 'unknown entity type' => [
            ContentSystemException::unknownEntityType('mystery_entity'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__UNKNOWN_ENTITY_TYPE',
            'mystery_entity',
        ];

        yield 'entity type resolution unsupported' => [
            ContentSystemException::entityTypeResolutionUnsupported(),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__ENTITY_TYPE_RESOLUTION_UNSUPPORTED',
            'supportsEntityType() returns true',
        ];

        yield 'invalid layout structure with violations' => [
            ContentSystemException::invalidLayoutStructure(
                new ConstraintViolationList([
                    new ConstraintViolation('id must be a non-empty string', null, [], null, '[0].id', null),
                    new ConstraintViolation('component must be a non-empty string', null, [], null, '[1].component', null),
                ])
            ),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__INVALID_LAYOUT_STRUCTURE',
            '[0].id: id must be a non-empty string; [1].component: component must be a non-empty string',
        ];

        yield 'binding specification duplicate' => [
            ContentSystemException::bindingSpecificationDuplicate('media-picker', 'core', 'app:Acme'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__BINDING_SPECIFICATION_DUPLICATE',
            'media-picker',
        ];

        yield 'binding specification load failed' => [
            ContentSystemException::bindingSpecificationLoadFailed('/path/x.yaml', 'missing or empty "id"'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__BINDING_SPECIFICATION_LOAD_FAILED',
            '/path/x.yaml',
        ];

        yield 'binding specification not found' => [
            ContentSystemException::bindingSpecificationNotFound('ghost'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__BINDING_SPECIFICATION_NOT_FOUND',
            'ghost',
        ];

        yield 'binding type mismatch' => [
            ContentSystemException::bindingTypeMismatch('spec-1', 'Sw:Media:Image', 'Sw:Product', 'el-1'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__BINDING_TYPE_MISMATCH',
            'Sw:Media:Image',
        ];

        yield 'mutation property unknown' => [
            ContentSystemException::mutationPropertyUnknown('el-1', 'ghost'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__MUTATION_PROPERTY_UNKNOWN',
            'Property "ghost" is not a primitive property declared by the type of element "el-1".',
        ];

        yield 'mutation property conflict' => [
            ContentSystemException::mutationPropertyConflict('el-1', 'text'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__MUTATION_PROPERTY_CONFLICT',
            'Property "text" of element "el-1" is both written and removed by the same update.',
        ];

        yield 'mutation property value rejected' => [
            ContentSystemException::mutationPropertyValueRejected('el-1', 'columns', 'string'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__MUTATION_PROPERTY_VALUE_REJECTED',
            'Value for property "columns" of element "el-1" does not match its declared type, but is string.',
        ];

        yield 'mutation property language key invalid' => [
            ContentSystemException::mutationPropertyLanguageKeyInvalid('el-1', 'label', 'de-DE'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__MUTATION_PROPERTY_LANGUAGE_KEY_INVALID',
            'Language key "de-DE" of translatable property "label" of element "el-1" is not a language id in lowercase UUID hex.',
        ];

        yield 'mutation property not translatable' => [
            ContentSystemException::mutationPropertyNotTranslatable('el-1', 'headline'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__MUTATION_PROPERTY_NOT_TRANSLATABLE',
            'Property "headline" is not a translatable property declared by the type of element "el-1".',
        ];

        // The Admin mutation 404 half of the pair whose other half is the 'layout not found' row above: that one
        // is the Store-API render-time 500 for a layout that should exist, this one answers an unknown {layoutId}.
        yield 'content layout not found as the admin mutation 404' => [
            ContentSystemException::contentLayoutNotFound('layout-1'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND',
            'Content layout "layout-1" was not found.',
        ];

        yield 'content layout draft not found' => [
            ContentSystemException::contentLayoutDraftNotFound('layout-1', 'draft-1'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__CONTENT_LAYOUT_DRAFT_NOT_FOUND',
            'Content layout "layout-1" has no draft "draft-1".',
        ];

        yield 'content layout revision not found' => [
            ContentSystemException::contentLayoutRevisionNotFound('layout-1', 'revision-1'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__CONTENT_LAYOUT_REVISION_NOT_FOUND',
            'Content layout "layout-1" has no revision "revision-1".',
        ];

        yield 'layout publish conflict' => [
            ContentSystemException::layoutPublishConflict('layout-1', 'draft-1', 'revision-1'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__LAYOUT_PUBLISH_CONFLICT',
            'Content layout "layout-1" went live as revision "revision-1" since draft "draft-1" was opened; publishing it would replace that state unseen. Open a new draft from the live revision.',
        ];

        yield 'layout label not found' => [
            ContentSystemException::layoutLabelNotFound('0188fa1b2c3d4e5f6a7b8c9d0e1f2a3e'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__LAYOUT_LABEL_NOT_FOUND',
            'The label with the id "0188fa1b2c3d4e5f6a7b8c9d0e1f2a3e" does not exist.',
        ];

        yield 'layout name not unique' => [
            ContentSystemException::layoutNameNotUnique('Winter sale'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__LAYOUT_NAME_NOT_UNIQUE',
            'A layout with the name "Winter sale" exists already.',
        ];

        yield 'layout label name not unique' => [
            ContentSystemException::layoutLabelNameNotUnique('Legal'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__LAYOUT_LABEL_NAME_NOT_UNIQUE',
            'A label with the name "Legal" exists already.',
        ];

        yield 'saved view of the layout overview not found' => [
            ContentSystemException::layoutOverviewViewNotFound('view-1'),
            Response::HTTP_NOT_FOUND,
            'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_NOT_FOUND',
            'Saved view "view-1" of the layout overview was not found.',
        ];

        yield 'saved view of the layout overview not owned' => [
            ContentSystemException::layoutOverviewViewNotOwned('view-1'),
            Response::HTTP_FORBIDDEN,
            'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_NOT_OWNED',
            'Saved view "view-1" of the layout overview can only be renamed, shared or deleted by the user who created it.',
        ];

        yield 'saved view of the layout overview without a user' => [
            ContentSystemException::layoutOverviewViewRequiresUser(),
            Response::HTTP_FORBIDDEN,
            'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_REQUIRES_USER',
            'A saved view of the layout overview belongs to a user; this request is not made by a user.',
        ];

        yield 'query of the layout overview with an invalid value' => [
            ContentSystemException::invalidLayoutOverviewQuery('labelIds.0', 'no id'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__INVALID_LAYOUT_OVERVIEW_QUERY',
            'The layout overview cannot list "labelIds.0" with the value "no id".',
        ];

        yield 'saved views of the layout overview at their limit' => [
            ContentSystemException::layoutOverviewViewLimitReached(50),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_LIMIT_REACHED',
            'A user can save at most 50 views of the layout overview. Delete a view to save a new one.',
        ];

        yield 'saved view of the layout overview shared by a user who cannot change layouts' => [
            ContentSystemException::layoutOverviewViewShareNotAllowed(),
            Response::HTTP_FORBIDDEN,
            'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED',
            'Only a user who can change layouts can share a view of the layout overview. Save the view as a personal view.',
        ];

        yield 'default layout cannot be deleted' => [
            ContentSystemException::layoutIsDefault('layout-1'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__LAYOUT_IS_DEFAULT',
            'Default content layouts cannot be deleted: "layout-1". Make a different layout the default first.',
        ];

        yield 'several default layouts cannot be deleted, with the same code' => [
            ContentSystemException::layoutIsDefault('layout-a', 'layout-b'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__LAYOUT_IS_DEFAULT',
            'Default content layouts cannot be deleted: "layout-a, layout-b". Make a different layout the default first.',
        ];

        yield 'nothing can be assigned to the layout' => [
            ContentSystemException::layoutNotAssignable('layout-1', 'landing_page'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__LAYOUT_NOT_ASSIGNABLE',
            'Content layout "layout-1" with the root source "landing_page" is no product or category template, so nothing can be assigned to it.',
        ];

        yield 'the layout cannot be a default' => [
            ContentSystemException::layoutCannotBeDefault('layout-1', 'landing_page'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__LAYOUT_CANNOT_BE_DEFAULT',
            'Content layout "layout-1" with the root source "landing_page" is no product or category template, so it cannot be a default.',
        ];

        yield 'layout version conflict' => [
            ContentSystemException::layoutVersionConflict('layout-1'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__LAYOUT_VERSION_CONFLICT',
            'Content layout "layout-1" was modified concurrently; the expected live revision or draft head no longer matches. Reload the layout or the draft and retry.',
        ];

        yield 'malformed revision id' => [
            ContentSystemException::invalidRevisionId('expectedHeadRevisionId', 'ABC'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__INVALID_REVISION_ID',
            '"expectedHeadRevisionId" must be a lower-case hexadecimal UUID, "ABC" given.',
        ];

        // The gated half of the root-source pair: membership is checked with this 400 on every write and
        // mutation path, before resolve()/sourceFor() is reached.
        yield 'unknown root source as the gating 400' => [
            ContentSystemException::unknownRootSource('mystery_source'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__UNKNOWN_ROOT_SOURCE',
            'Unknown root source "mystery_source". It is not a registered root source.',
        ];

        // The ungated half: reaching the registry's resolve() with an unregistered id is a programming error in
        // a caller that skipped the membership gate, so a 500 rather than the client-facing 400 above.
        yield 'root source resolution unsupported as the ungated-caller 500' => [
            ContentSystemException::rootSourceResolutionUnsupported('mystery_source'),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__ROOT_SOURCE_RESOLUTION_UNSUPPORTED',
            'is not registered and cannot be resolved',
        ];

        yield 'invalid field value range' => [
            ContentSystemException::invalidFieldValueRange('columns', 1, 0),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INVALID_FIELD_VALUE_RANGE',
            'expected a minimum of 1, got 0',
        ];

        yield 'unknown style breakpoint reusing the map-key code' => [
            ContentSystemException::unknownStyleBreakpoint('padding', 'xxl', ['xs', 'sm']),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__INVALID_MAP_KEY',
            'has no breakpoint "xxl"; expected one of xs, sm.',
        ];

        yield 'layout preset duplicate' => [
            ContentSystemException::layoutPresetDuplicate('hero-preset'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__LAYOUT_PRESET_DUPLICATE',
            'hero-preset',
        ];

        yield 'layout preset circular reference' => [
            ContentSystemException::layoutPresetCircularReference(['App:A', 'App:B', 'App:A']),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__LAYOUT_PRESET_CIRCULAR_REFERENCE',
            'Layout preset "App:A" has a circular reference: App:A -> App:B -> App:A',
        ];

        yield 'layout preset unknown reference' => [
            ContentSystemException::layoutPresetUnknownReference('App:Missing', ['App:A', 'App:B']),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__LAYOUT_PRESET_UNKNOWN_REFERENCE',
            'Layout preset "App:A" references unknown preset "App:Missing" via App:A -> App:B -> App:Missing',
        ];

        yield 'layout preset too many references' => [
            ContentSystemException::layoutPresetTooManyReferences('App:A', 1000),
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'CONTENT_SYSTEM__LAYOUT_PRESET_TOO_MANY_REFERENCES',
            'Layout preset "App:A" reaches the limit of 1000 nested presets',
        ];

        yield 'style option duplicate' => [
            ContentSystemException::styleOptionDuplicate('padding', 'core', 'MyPlugin'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__STYLE_OPTION_DUPLICATE',
            'padding',
        ];

        yield 'binding specification reserved id' => [
            ContentSystemException::bindingSpecificationReservedId('default', 'Sw:Product:Card', 'bindings/default.yaml'),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__BINDING_SPECIFICATION_RESERVED_ID',
            'is reserved for the synthesized default of element type "Sw:Product:Card"',
        ];

        yield 'binding specification default ambiguous' => [
            ContentSystemException::bindingSpecificationDefaultAmbiguous('Sw:Product:Card', ['core:a', 'core:b']),
            Response::HTTP_CONFLICT,
            'CONTENT_SYSTEM__BINDING_SPECIFICATION_DEFAULT_AMBIGUOUS',
            'core:a, core:b',
        ];

        yield 'binding root source not scoped' => [
            ContentSystemException::bindingRootSourceNotScoped('core:Sw:Navigation:Breadcrumb', 'breadcrumb', 'crumb-1', 'landing_page'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__BINDING_ROOT_SOURCE_NOT_SCOPED',
            'Binding specification "core:Sw:Navigation:Breadcrumb" cannot wire key "breadcrumb" of element "crumb-1": its config is scoped by root source, but carries no value for root source "landing_page".',
        ];

        yield 'binding root source not scoped, without a root source' => [
            ContentSystemException::bindingRootSourceNotScoped('core:Sw:Navigation:Breadcrumb', 'breadcrumb', 'crumb-1', null),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__BINDING_ROOT_SOURCE_NOT_SCOPED',
            'Binding specification "core:Sw:Navigation:Breadcrumb" cannot wire key "breadcrumb" of element "crumb-1": its config is scoped by root source, but the layout has no root source.',
        ];

        yield 'binding root source not scoped, for the root source named none' => [
            ContentSystemException::bindingRootSourceNotScoped('core:Sw:Navigation:Breadcrumb', 'breadcrumb', 'crumb-1', 'none'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__BINDING_ROOT_SOURCE_NOT_SCOPED',
            'Binding specification "core:Sw:Navigation:Breadcrumb" cannot wire key "breadcrumb" of element "crumb-1": its config is scoped by root source, but carries no value for root source "none".',
        ];

        yield 'binding root source not scoped, without an element' => [
            ContentSystemException::bindingRootSourceNotScoped('core:Sw:Navigation:Breadcrumb', 'breadcrumb', null, 'landing_page'),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__BINDING_ROOT_SOURCE_NOT_SCOPED',
            'Binding specification "core:Sw:Navigation:Breadcrumb" cannot wire key "breadcrumb": its config is scoped by root source, but carries no value for root source "landing_page".',
        ];

        yield 'binding root source not scoped, without an element and without a root source' => [
            ContentSystemException::bindingRootSourceNotScoped('core:Sw:Navigation:Breadcrumb', 'breadcrumb', null, null),
            Response::HTTP_BAD_REQUEST,
            'CONTENT_SYSTEM__BINDING_ROOT_SOURCE_NOT_SCOPED',
            'Binding specification "core:Sw:Navigation:Breadcrumb" cannot wire key "breadcrumb": its config is scoped by root source, but the layout has no root source.',
        ];
    }

    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function configSerializerMessageFormProvider(): iterable
    {
        yield 'without element id' => [
            'yaml', null, 'Config serializer for source "yaml" is not registered',
        ];
        yield 'with element id' => [
            'yaml', 'elem-1', 'Config serializer for source "yaml" is not registered. Element ID: "elem-1"',
        ];
    }
}
