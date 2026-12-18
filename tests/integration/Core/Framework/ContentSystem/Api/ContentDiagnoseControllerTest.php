<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentDiagnoseControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const DIAGNOSE_URL = '/api/_action/content-system/layout/diagnose';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new IdsCollection();
    }

    #[TestDox('reports a well-formed verdict for a layout of registered components without a bound source')]
    public function testDiagnoseReportsWellFormed(): void
    {
        $body = $this->diagnose(['layout' => [$this->element($this->registeredComponent())]]);

        static::assertTrue($body['diagnostics']['wellFormed']);
        static::assertArrayHasKey('resolutions', $body);
    }

    #[TestDox('reports an unregistered component as an intrinsic violation without persisting')]
    public function testDiagnoseReportsUnregisteredComponent(): void
    {
        $body = $this->diagnose(['layout' => [$this->element('Sw:Test:DefinitelyUnregistered')]]);

        static::assertFalse($body['diagnostics']['wellFormed']);
        $codes = array_column($body['diagnostics']['violations'], 'code');
        static::assertContains('unregistered_component', $codes);
    }

    #[TestDox('reports an unregistered style option as an unknown_style_option violation keyed on the option name')]
    public function testDiagnoseReportsUnknownStyleOption(): void
    {
        $element = $this->element($this->registeredComponent());
        $element['style'] = ['definitely-not-a-style-option' => ['xs' => 'x']];

        $body = $this->diagnose(['layout' => [$element]]);

        static::assertFalse($body['diagnostics']['wellFormed']);

        $violations = array_values(array_filter(
            $body['diagnostics']['violations'],
            static fn (array $violation): bool => $violation['code'] === 'unknown_style_option',
        ));

        static::assertCount(1, $violations);
        static::assertSame('intrinsic', $violations[0]['scope']);
        static::assertSame('error', $violations[0]['severity']);
        static::assertSame('definitely-not-a-style-option', $violations[0]['key']);
    }

    /**
     * The element-local client defects reach the route as catalogued client-defect codes, so the diagnose body
     * reports each on the offending element instead of the request failing: the codec throws on decode, and the
     * lintable decode collects a catalogued code as an `invalid_config` violation in a 200 body.
     *
     * The layout carries a well-formed sibling beside the defective element. Without it the attribution and the
     * count assert nothing: one root yields at most one caught exception, and the lintable decode attributes to
     * the id the pre-decode gate read off that same and only element, so both would hold whatever the route did.
     *
     * @param array<string, mixed> $defect
     */
    #[DataProvider('elementLocalClientDefectProvider')]
    #[TestDox('reports $_dataName as an invalid_config violation attributed to the offending element')]
    public function testDiagnoseReportsAnElementLocalClientDefect(array $defect, string $expectedMessage): void
    {
        $elementId = $this->ids->get('element');

        $body = $this->diagnose(['layout' => [
            [
                'id' => $elementId,
                'component' => $this->registeredComponent(),
                'properties' => [],
                ...$defect,
            ],
            [
                'id' => $this->ids->get('well-formed-sibling'),
                'component' => $this->registeredComponent(),
                'properties' => [],
            ],
        ]]);

        static::assertFalse($body['diagnostics']['wellFormed']);

        $violations = array_values(array_filter(
            $body['diagnostics']['violations'],
            static fn (array $violation): bool => $violation['code'] === 'invalid_config',
        ));

        static::assertCount(1, $violations);
        static::assertSame($elementId, $violations[0]['elementId']);
        static::assertSame($expectedMessage, $violations[0]['message']);
    }

    /**
     * `Sw:Content:Text` rather than `registeredComponent()`: the rule keys off a property whose declared type
     * carries `translatable: true`, and `text` is the shipped one. The map also carries the anchor entry, so
     * the reported key is the dangling one rather than the only one there is.
     */
    #[TestDox('reports a translatable entry keyed by a non-existent language as a dangling_language warning')]
    public function testDiagnoseReportsADanglingLanguageEntry(): void
    {
        $elementId = $this->ids->get('element');
        $danglingLanguageId = $this->ids->get('dangling-language');

        $body = $this->diagnose(['layout' => [[
            'id' => $elementId,
            'component' => 'Sw:Content:Text',
            'properties' => ['text' => [
                Defaults::LANGUAGE_SYSTEM => 'Anchor copy',
                $danglingLanguageId => 'Copy for a language that does not exist',
            ]],
        ]]]);

        $violations = array_values(array_filter(
            $body['diagnostics']['violations'],
            static fn (array $violation): bool => $violation['code'] === 'dangling_language',
        ));

        static::assertCount(1, $violations);
        static::assertSame($elementId, $violations[0]['elementId']);
        static::assertSame('text', $violations[0]['key']);
        static::assertSame('intrinsic', $violations[0]['scope']);
        static::assertSame('warning', $violations[0]['severity']);
        static::assertStringContainsString($danglingLanguageId, $violations[0]['message']);
        // A warning gates nothing: the layout stays well-formed with the entry sitting unread.
        static::assertTrue($body['diagnostics']['wellFormed']);
    }

    /**
     * The anchor rule on a REQUIRED translatable property, which no shipped type declares — every shipped
     * translatable property is optional, so the subject is {@see TestElementTypeLoader::TRANSLATABLE_REQUIRED}.
     * The map carries an entry, so a satisfaction rule reading "the key is present and non-null" would report
     * nothing; only the anchor key satisfies. `unresolved_required` is binding scope, so the `rootSource` is
     * what makes the route run the check at all.
     *
     * The entry's key names no `language` row, which also earns a `dangling_language` warning. Nothing here
     * reads it: a warning gates nothing, and this filter selects on the code.
     */
    #[TestDox('reports a required translatable property whose map carries no anchor entry as unresolved_required')]
    public function testDiagnoseReportsAMissingAnchorOnARequiredTranslatableProperty(): void
    {
        $elementId = $this->ids->get('element');

        $body = $this->diagnose([
            'rootSource' => 'product',
            'layout' => [[
                'id' => $elementId,
                'component' => TestElementTypeLoader::TRANSLATABLE_REQUIRED,
                'properties' => ['label' => [$this->ids->get('other-language') => 'Label copy']],
            ]],
        ]);

        $violations = array_values(array_filter(
            $body['diagnostics']['violations'],
            static fn (array $violation): bool => $violation['code'] === 'unresolved_required',
        ));

        static::assertCount(1, $violations);
        static::assertSame($elementId, $violations[0]['elementId']);
        static::assertSame('label', $violations[0]['key']);
        static::assertSame('binding', $violations[0]['scope']);
        static::assertSame('error', $violations[0]['severity']);
        static::assertSame('Required property "label" has no value.', $violations[0]['message']);
        static::assertFalse($body['diagnostics']['resolvable']);
    }

    #[TestDox('reports no unresolved_required for a required translatable property whose map carries the anchor entry')]
    public function testDiagnoseAcceptsAnAnchorEntryOnARequiredTranslatableProperty(): void
    {
        $body = $this->diagnose([
            'rootSource' => 'product',
            'layout' => [[
                'id' => $this->ids->get('element'),
                'component' => TestElementTypeLoader::TRANSLATABLE_REQUIRED,
                'properties' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Label copy']],
            ]],
        ]);

        static::assertSame([], array_column($body['diagnostics']['violations'], 'code'));
        static::assertTrue($body['diagnostics']['resolvable']);
    }

    #[TestDox('serves a root-ambient candidate as origin root with a null provider element id at every depth, beside the ancestor-provided parent candidate')]
    public function testDiagnoseServesRootAndParentOriginsForANestedElement(): void
    {
        // Sw:Product:PriceDisplay declares a SalesChannelProductEntity `product` property, and the `product`
        // root source supplies exactly that FQCN as root-ambient context, so both elements are offered it. The
        // root element takes that ambient value through its own root-scoped consumer, which is what backs the
        // `product` it provides downstream and puts a second, element-addressed candidate beside the ambient
        // one on the child. Without that consumer nothing would deliver a value into the root element at
        // render, and its provider would be exposed to no one.
        $rootId = $this->ids->get('provider-root');
        $childId = $this->ids->get('nested-child');

        $body = $this->diagnose([
            'rootSource' => 'product',
            'layout' => [[
                'id' => $rootId,
                'component' => 'Sw:Product:PriceDisplay',
                'properties' => [],
                'providesContext' => ['product' => ['type' => 'single', 'distribution' => 'broadcast']],
                'acceptsContext' => ['product' => ['type' => 'single', 'required' => true, 'scope' => 'root']],
                'slots' => ['content' => [[
                    'id' => $childId,
                    'component' => 'Sw:Product:PriceDisplay',
                    'properties' => [],
                ]]],
            ]],
        ]);

        $topLevelRoots = $this->candidatesWithOrigin($this->productResolution($body, $rootId), 'root');
        $nested = $this->productResolution($body, $childId);
        $nestedRoots = $this->candidatesWithOrigin($nested, 'root');
        $nestedParents = $this->candidatesWithOrigin($nested, 'parent');

        // Depth-independence: the ambient offer reaches the nested element with no wiring in between, and it
        // carries no provider address, because no element supplies it.
        static::assertCount(1, $topLevelRoots);
        static::assertNull($topLevelRoots[0]['providerElementId']);
        static::assertCount(1, $nestedRoots);
        static::assertNull($nestedRoots[0]['providerElementId']);
        static::assertSame('product', $nestedRoots[0]['contextKey']);

        // Element-provided context keeps the `parent` origin and names the ancestor that provides it.
        static::assertCount(1, $nestedParents);
        static::assertSame($rootId, $nestedParents[0]['providerElementId']);

        // Root outranks Parent in the default pick.
        static::assertSame('root', $nested['resolved']['origin']);
    }

    #[TestDox('treats an empty rootSource as absent and reports intrinsic well-formedness without gating')]
    public function testDiagnoseTreatsEmptyRootSourceAsAbsent(): void
    {
        $body = $this->diagnose([
            'layout' => [$this->element($this->registeredComponent())],
            'rootSource' => '',
        ]);

        static::assertTrue($body['diagnostics']['wellFormed']);
    }

    #[TestDox('rejects an unknown rootSource with a 400 and the unknownRootSource code, never reaching resolve')]
    public function testDiagnoseRejectsUnknownRootSource(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::DIAGNOSE_URL, [
            'rootAssociations' => [],
            'layout' => [$this->element($this->registeredComponent())],
            'rootSource' => 'definitely-not-a-root-source',
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::UNKNOWN_ROOT_SOURCE, array_column($body['errors'], 'code'));
    }

    /**
     * @param array<string, mixed> $unknownFields
     */
    #[DataProvider('unknownRequestFields')]
    #[TestDox('rejects an unknown request field with a 400 and the unknownRequestField code')]
    public function testDiagnoseRejectsUnknownRequestField(array $unknownFields): void
    {
        $this->getBrowser()->jsonRequest('POST', self::DIAGNOSE_URL, [
            'rootAssociations' => [],
            'layout' => [$this->element($this->registeredComponent())],
            ...$unknownFields,
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::UNKNOWN_REQUEST_FIELD, array_column($body['errors'], 'code'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unknownRequestFields(): iterable
    {
        yield 'entity context belongs to preview' => [['entityType' => 'product']];
        yield 'runtime context is no longer supported' => [[
            'runtimeContext' => [
                'entityType' => 'product',
                'entityId' => 'product-id',
                'salesChannelId' => 'sales-channel-id',
            ],
        ]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function elementLocalClientDefectProvider(): iterable
    {
        yield 'a numeric wiring key' => [
            ['properties' => [1 => 'x']],
            'Element property map key must be string, got int',
        ];

        yield 'two consumers sharing one base key' => [
            ['acceptsContext' => [
                'product' => ['type' => 'single', 'required' => false],
                'category' => ['type' => 'single', 'required' => false, 'propertyAlias' => 'product'],
            ]],
            'Property key "product" is used by both context "product" and "category". Each propertyAlias must be unique within an element.',
        ];

        yield 'a redistributing consumer keyed by a dotted path' => [
            ['acceptsContext' => [
                'product.manufacturer' => ['type' => 'single', 'required' => false, 'redistribute' => true],
            ]],
            'Context key "product.manufacturer" uses dot notation and cannot be redistributed. Only base keys support redistribution.',
        ];

        yield 'a redistributing consumer whose derived key an authored provider holds' => [
            [
                'providesContext' => ['product' => ['type' => 'single', 'distribution' => 'broadcast']],
                'acceptsContext' => ['product' => ['type' => 'single', 'required' => false, 'redistribute' => true]],
            ],
            'Context key "product" has both redistribute:true and explicit providesContext. Use one or the other.',
        ];
    }

    public function testDiagnoseReportsMalformedInlineTokenWithoutAborting(): void
    {
        $element = $this->element('Sw:Content:Text');
        $element['properties'] = ['text' => [Defaults::LANGUAGE_SYSTEM => 'Hello {{map:product}}']];

        $body = $this->diagnose(['layout' => [$element], 'rootSource' => 'product']);

        $violations = $this->violationsWithCode($body, 'invalid_mapping');
        static::assertCount(1, $violations);
        static::assertSame($element['id'], $violations[0]['elementId']);
        static::assertSame('text', $violations[0]['key']);
        static::assertSame('binding', $violations[0]['scope']);
        static::assertTrue($body['diagnostics']['wellFormed']);
    }

    /**
     * The gap this closes end-to-end: `Sw:Media:Gallery.mediaItems` declares a `MediaCollection`, and
     * `category.media` is a single `MediaEntity`, so the catalogue can prove the mapping wrong. Before, the
     * write gate proved it and the diagnose route said nothing — the author saw no error and an element that
     * rendered nothing, and only found out on save.
     */
    #[TestDox('reports a type-incompatible mapping as an invalid_mapping violation keyed on the mapped property')]
    public function testDiagnoseReportsAnInadmissibleMapping(): void
    {
        $body = $this->diagnose([
            'rootSource' => 'category',
            'layout' => [[
                'id' => $this->ids->get('element'),
                'component' => 'Sw:Media:Gallery',
                'properties' => [],
                'acceptsContext' => [
                    'mediaItems' => ['type' => 'single', 'required' => false, 'scope' => 'root', 'source' => MappingSourceReference::fromRootPath('category.media')->jsonSerialize()],
                ],
            ]],
        ]);

        $violations = $this->violationsWithCode($body, 'invalid_mapping');

        static::assertCount(1, $violations);
        static::assertSame('binding', $violations[0]['scope']);
        static::assertSame('error', $violations[0]['severity']);
        static::assertSame($this->ids->get('element'), $violations[0]['elementId']);
        static::assertSame('mediaItems', $violations[0]['key']);
        // Binding-scope, so the layout is still well-formed and only resolvability fails: the tree is fine in
        // isolation and wrong only against this particular bound source's catalogue.
        static::assertTrue($body['diagnostics']['wellFormed']);
        static::assertFalse($body['diagnostics']['resolvable']);
    }

    /**
     * The reason the source is a separate input rather than something the analysis derives: without it there is
     * no catalogue to judge against, and guessing one would report a legal mapping as broken.
     *
     * @param array<string, mixed> $rootSourcePayload
     */
    #[DataProvider('unboundRootSourceProvider')]
    #[TestDox('leaves the same mapping unjudged when the request names no root source')]
    public function testDiagnoseLeavesAMappingUnjudgedWithoutARootSource(array $rootSourcePayload): void
    {
        $body = $this->diagnose([
            ...$rootSourcePayload,
            'layout' => [[
                'id' => $this->ids->get('element'),
                'component' => 'Sw:Media:Gallery',
                'properties' => [],
                'acceptsContext' => [
                    'mediaItems' => ['type' => 'single', 'required' => false, 'scope' => 'root', 'source' => MappingSourceReference::fromRootPath('category.media')->jsonSerialize()],
                ],
            ]],
        ]);

        static::assertSame([], $this->violationsWithCode($body, 'invalid_mapping'));
    }

    /**
     * Without a root source no path resolves, so the mapping is not judged; under the root source `category` the same
     * mapping is reported as missing the `media` association.
     *
     * @param array<string, mixed> $rootSourcePayload
     */
    #[DataProvider('unboundRootSourceProvider')]
    #[TestDox('reports no missing_root_association for a mapping when the request names no root source')]
    public function testDiagnoseReportsNoMissingRootAssociationWithoutARootSource(array $rootSourcePayload): void
    {
        $payload = $this->categoryMediaMappingPayload([]);
        unset($payload['rootSource']);

        $body = $this->diagnose([...$payload, ...$rootSourcePayload]);

        static::assertSame([], $this->violationsWithCode($body, 'missing_root_association'));
    }

    /**
     * @param array<string, mixed> $rootSourcePayload
     */
    #[DataProvider('unboundRootSourceProvider')]
    public function testDiagnoseReportsThatInlineTokensRequireARootSource(array $rootSourcePayload): void
    {
        $element = $this->element('Sw:Content:Text');
        $element['properties'] = ['text' => [Defaults::LANGUAGE_SYSTEM => 'Hello {{map:product.name}}']];

        $body = $this->diagnose(['layout' => [$element], ...$rootSourcePayload]);

        $violations = $this->violationsWithCode($body, 'invalid_mapping');
        static::assertCount(1, $violations);
        static::assertSame($element['id'], $violations[0]['elementId']);
        static::assertSame('text', $violations[0]['key']);
        static::assertSame('binding', $violations[0]['scope']);
        static::assertSame(
            ContentSystemException::inlineMappingFaultInLanguageEntry(
                ContentSystemException::inlineMappingRequiresRootSource('product.name', 'text'),
                Defaults::LANGUAGE_SYSTEM,
            )->getMessage(),
            $violations[0]['message'],
        );
        static::assertTrue($body['diagnostics']['wellFormed']);
        static::assertFalse($body['diagnostics']['resolvable']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unboundRootSourceProvider(): iterable
    {
        yield 'omitted source' => [[]];
        yield 'null source' => [['rootSource' => null]];
        yield 'empty source' => [['rootSource' => '']];
    }

    #[TestDox('admits a mapping the bound root source catalogues')]
    public function testDiagnoseAdmitsACataloguedMapping(): void
    {
        $body = $this->diagnose([
            'rootSource' => 'category',
            'layout' => [[
                'id' => $this->ids->get('element'),
                'component' => 'Sw:Media:Image',
                'properties' => [],
                'dataRequirements' => [
                    'media' => ['source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']],
                ],
                'acceptsContext' => [
                    'media' => ['type' => 'single', 'required' => false, 'scope' => 'root', 'source' => MappingSourceReference::fromRootPath('category.media')->jsonSerialize()],
                ],
            ]],
        ]);

        static::assertSame([], $this->violationsWithCode($body, 'invalid_mapping'));
    }

    #[TestDox('rejects a request without rootAssociations with a 400')]
    public function testDiagnoseRejectsARequestWithoutRootAssociations(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::DIAGNOSE_URL, [
            'layout' => [$this->element($this->registeredComponent())],
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
    }

    #[TestDox('rejects a root association path with an empty segment with a 400')]
    public function testDiagnoseRejectsAMalformedRootAssociationPath(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::DIAGNOSE_URL, [
            'rootAssociations' => ['cover..media'],
            'layout' => [$this->element($this->registeredComponent())],
            'rootSource' => 'product',
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString(RootAssociationList::INVALID_ERROR, (string) $response->getContent());
    }

    #[TestDox('answers 200 for a well-formed root association path that does not resolve against the root source')]
    public function testDiagnoseDoesNotJudgeTheResolvabilityOfTheList(): void
    {
        $body = $this->diagnose([
            'rootAssociations' => ['definitelyNotAnAssociation'],
            'layout' => [$this->element($this->registeredComponent())],
            'rootSource' => 'product',
        ]);

        static::assertTrue($body['diagnostics']['wellFormed']);
    }

    #[TestDox('reports a mapping whose candidate needs an unlisted association as a missing_root_association warning')]
    public function testDiagnoseReportsAMappingWhoseCandidateAssociationIsNotListed(): void
    {
        $body = $this->diagnose($this->categoryMediaMappingPayload([]));

        $violations = $this->violationsWithCode($body, 'missing_root_association');
        static::assertCount(1, $violations);
        static::assertSame('binding', $violations[0]['scope']);
        static::assertSame('warning', $violations[0]['severity']);
        static::assertSame($this->ids->get('element'), $violations[0]['elementId']);
        static::assertSame('media', $violations[0]['key']);
        static::assertSame('Mapping "category.media" needs the root associations "media", which the layout does not list.', $violations[0]['message']);
        static::assertTrue($body['diagnostics']['resolvable']);
    }

    #[TestDox('reports no missing_root_association when the list holds the association the mapping needs')]
    public function testDiagnoseReportsNothingWhenTheListCoversTheMapping(): void
    {
        $body = $this->diagnose($this->categoryMediaMappingPayload(['media']));

        static::assertSame([], $this->violationsWithCode($body, 'missing_root_association'));
    }

    #[TestDox('reports a whole-entity product mapping whose default specification declares an unlisted association')]
    public function testDiagnoseReportsAWholeEntityMappingWhoseDefaultSpecificationAssociationIsNotListed(): void
    {
        $body = $this->diagnose([
            'rootAssociations' => [],
            'rootSource' => 'product',
            'layout' => [[
                'id' => $this->ids->get('element'),
                'component' => 'Sw:Product:Manufacturer',
                'properties' => [],
                'acceptsContext' => [
                    'product' => ['type' => 'single', 'required' => false, 'scope' => 'root', 'source' => MappingSourceReference::root('product')->jsonSerialize()],
                ],
            ]],
        ]);

        $violations = $this->violationsWithCode($body, 'missing_root_association');
        static::assertCount(1, $violations);
        static::assertSame('product', $violations[0]['key']);
        static::assertSame('Mapping "product" needs the root associations "manufacturer.media", which the layout does not list.', $violations[0]['message']);
    }

    /**
     * @param list<string> $rootAssociations
     *
     * @return array<string, mixed>
     */
    private function categoryMediaMappingPayload(array $rootAssociations): array
    {
        return [
            'rootAssociations' => $rootAssociations,
            'rootSource' => 'category',
            'layout' => [[
                'id' => $this->ids->get('element'),
                'component' => 'Sw:Media:Image',
                'properties' => [],
                'dataRequirements' => [
                    'media' => ['source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']],
                ],
                'acceptsContext' => [
                    'media' => ['type' => 'single', 'required' => false, 'scope' => 'root', 'source' => MappingSourceReference::fromRootPath('category.media')->jsonSerialize()],
                ],
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function violationsWithCode(array $body, string $code): array
    {
        static::assertIsArray($body['diagnostics']['violations']);

        return array_values(array_filter(
            $body['diagnostics']['violations'],
            static fn (array $violation): bool => $violation['code'] === $code,
        ));
    }

    /**
     * The `product` property resolution of one element, off the diagnose body's resolutions map.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function productResolution(array $body, string $elementId): array
    {
        static::assertIsArray($body['resolutions']);
        static::assertArrayHasKey($elementId, $body['resolutions']);
        static::assertIsArray($body['resolutions'][$elementId]);

        $matches = array_values(array_filter(
            $body['resolutions'][$elementId],
            static fn (array $resolution): bool => $resolution['key'] === 'product',
        ));

        static::assertCount(1, $matches);

        return $matches[0];
    }

    /**
     * @param array<string, mixed> $resolution
     *
     * @return list<array<string, mixed>>
     */
    private function candidatesWithOrigin(array $resolution, string $origin): array
    {
        static::assertIsArray($resolution['candidates']);

        return array_values(array_filter(
            $resolution['candidates'],
            static fn (array $candidate): bool => $candidate['origin'] === $origin,
        ));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function diagnose(array $payload): array
    {
        $this->getBrowser()->jsonRequest('POST', self::DIAGNOSE_URL, ['rootAssociations' => [], ...$payload]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function element(string $component): array
    {
        return ['id' => $this->ids->get('element'), 'component' => $component, 'properties' => []];
    }

    private function registeredComponent(): string
    {
        $types = $this->getContainer()->get(ContentSystemElementTypeRegistry::class)->all();
        $name = array_key_first($types);
        static::assertIsString($name);

        return $name;
    }
}
