<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\SalesChannel;

use Doctrine\DBAL\Connection;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\StoreApiGenerator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\ContentLayoutFixtureBehaviour;
use Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\LayoutDefaultSeederTest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates the encoded body each content route serves against the OpenAPI schema that same route's entry
 * declares for its 200 response, over the four generated routes of the main section, one per output format.
 *
 * The schema is taken from the assembled Store API document rather than from a fragment file on disk: the
 * `$ref` comes off the route's own `responses.200.content.application/json.schema` entry, and the component it
 * names is resolved inside the same document. A page schema references its node schema by `$ref`, which only
 * resolves against the whole document, and taking the document is also what makes a component that stops being
 * reachable show up here. The request URL is derived from the same path key, so the body validated is the body
 * of the entry that declared the schema.
 *
 * The main section resolves by path, so its routes carry a `{path}` parameter and its layout is bound to a
 * category. Nothing about that resolution is stubbed: each row asserts the served page `id` is the fixture's
 * own layout, so a route that resolved something else fails rather than validating a body this test never
 * built.
 *
 * Two fixtures, because the empty cases and the populated ones cannot be the same layout: a page
 * whose `data` and `assignments` maps are empty is a page on which no element resolved anything, which leaves
 * no populated tree to validate. `createPopulatedLayout()` carries nested slots, element style and hydrated as
 * well as primitive property values; `createEmptyCaseLayout()` carries a single element with no properties, no
 * slots and no style, which is simultaneously the page-level empty case.
 *
 * @internal
 */
#[Package('framework')]
#[Group('store-api')]
class ContentRouteResponseSchemaConformanceTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    /**
     * The id the assembled Store API document's `components` node is registered under, so a `#/components/...`
     * pointer taken off a route entry resolves against it verbatim.
     */
    private const SCHEMA_DOCUMENT_URI = 'https://schema.shopware.test/store-api.json';

    private const LAYOUT_NAME = 'content-route-schema-conformance';

    private const LAYOUT_VERSION = '1.0.0';

    /**
     * The string the populated fixture stores under {@see Defaults::LANGUAGE_SYSTEM} on the translatable
     * `Sw:Content:Text.text` property. The browser requests the system language, so language reduction picks
     * that entry and the wire carries this string bare — which is the shape the schema declares.
     */
    private const TEXT_VALUE = 'Alpha copy';

    private const MEDIA_FILE_NAME = 'content-route-schema-probe';

    private const MEDIA_PATH = 'media/content-route-schema-probe.png';

    private IdsCollection $ids;

    private KernelBrowser $browser;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $storeApiDocument = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ids = new IdsCollection();
        $this->browser = $this->createSalesChannelBrowser();
    }

    /**
     * One case per generated content route: the path key its schema hangs off in the assembled document.
     *
     * @return \Generator<string, array{string}>
     */
    public static function routeProvider(): \Generator
    {
        yield 'main full, ContentPage' => ['/content/{path}'];
        yield 'main decomposed, ContentDecomposedPage' => ['/content-decomposed/{path}'];
        yield 'main skeleton, ContentSkeletonPage' => ['/content-skeleton/{path}'];
        yield 'main data, ContentDataPage' => ['/content-data/{path}'];
    }

    #[DataProvider('routeProvider')]
    #[TestDox('validates a populated body against the schema its own route entry declares')]
    public function testPopulatedBodyValidatesAgainstTheSchemaItsRouteDeclares(string $schemaPath): void
    {
        $this->createPopulatedLayout();

        $body = $this->servedBody($schemaPath);

        static::assertSame(
            [],
            $this->schemaViolations($schemaPath, $body),
            \sprintf('The populated body of "%s" does not validate against %s.', $schemaPath, $this->declaredResponseSchemaRef($schemaPath)),
        );
    }

    #[DataProvider('routeProvider')]
    #[TestDox('validates an empty-case body against the schema its own route entry declares')]
    public function testEmptyCaseBodyValidatesAgainstTheSchemaItsRouteDeclares(string $schemaPath): void
    {
        $this->createEmptyCaseLayout();

        $body = $this->servedBody($schemaPath);

        static::assertSame(
            [],
            $this->schemaViolations($schemaPath, $body),
            \sprintf('The empty-case body of "%s" does not validate against %s.', $schemaPath, $this->declaredResponseSchemaRef($schemaPath)),
        );
    }

    /**
     * The main-section formats a page with item values reaches, each with the item member it carries; the
     * skeleton carries none and is checked for conformance alone.
     *
     * @return \Generator<string, array{string, string|null}>
     */
    public static function itemValuedRouteProvider(): \Generator
    {
        yield 'full, ContentPage' => ['/content/{path}', 'itemProperties'];
        yield 'decomposed, ContentDecomposedPage' => ['/content-decomposed/{path}', 'itemAssignments'];
        yield 'skeleton, ContentSkeletonPage' => ['/content-skeleton/{path}', null];
        yield 'data, ContentDataPage' => ['/content-data/{path}', 'itemAssignments'];
    }

    #[DataProvider('itemValuedRouteProvider')]
    #[TestDox('validates a body carrying item values against the schema its own route entry declares')]
    public function testItemValuedBodyValidatesAgainstTheSchemaItsRouteDeclares(string $schemaPath, ?string $itemMember): void
    {
        $this->createItemValuedLayout();

        $body = $this->servedBody($schemaPath);

        if ($itemMember !== null) {
            static::assertStringContainsString('"' . $itemMember . '"', (string) json_encode($body), 'The fixture must serve the item member it validates.');
        }
        static::assertSame(
            [],
            $this->schemaViolations($schemaPath, $body),
            \sprintf('The item-valued body of "%s" does not validate against %s.', $schemaPath, $this->declaredResponseSchemaRef($schemaPath)),
        );
    }

    #[TestDox('serves the empty-case element with an empty property map and no slots or style key at all')]
    public function testTheEmptyCaseElementReallyCarriesTheElementLevelEmptyCase(): void
    {
        $this->createEmptyCaseLayout();

        $elements = $this->decodeAsArray($this->requestBody($this->requestUri('/content/{path}')))['elements'] ?? null;
        static::assertIsArray($elements);
        static::assertCount(1, $elements);

        $element = $elements[0];
        static::assertIsArray($element);
        static::assertSame($this->ids->get('bare-element'), $element['id'] ?? null);
        static::assertSame([], $element['properties'] ?? null, 'The empty property map must reach the wire as [].');
        static::assertArrayNotHasKey('slots', $element);
        static::assertArrayNotHasKey('style', $element);
    }

    #[TestDox('serves the empty-case page with an empty data map and an empty assignments map')]
    public function testTheEmptyCasePageReallyCarriesThePageLevelEmptyCase(): void
    {
        $this->createEmptyCaseLayout();

        $body = $this->decodeAsArray($this->requestBody($this->requestUri('/content-data/{path}')));

        static::assertSame([], $body['data'] ?? null, 'The empty data map must reach the wire as [].');
        static::assertSame([], $body['assignments'] ?? null, 'The empty assignments map must reach the wire as [].');
    }

    /**
     * The instrument control. Without it a schema that resolved to something permissive — or a validator wired
     * to the wrong document — would report every body as conformant and this file would pass vacuously.
     */
    #[TestDox('names the JSON pointer and the schema keyword when a member the declared schema requires is missing')]
    public function testValidationNamesThePointerAndKeywordOfAMissingRequiredMember(): void
    {
        $this->createPopulatedLayout();

        $members = get_object_vars($this->servedBody('/content/{path}'));

        $violations = $this->schemaViolations('/content/{path}', (object) array_diff_key($members, ['apiAlias' => null]));

        static::assertArrayHasKey('apiAlias', $members, 'The control removes a member the served body really carries.');
        static::assertNotSame([], $violations);
        static::assertStringContainsString('[required]', implode("\n", $violations));
        static::assertStringContainsString('apiAlias', implode("\n", $violations));
    }

    /**
     * The decoded body of the route the path key names, proven to be the fixture's own page before anything is
     * asserted about its shape. Without this a route resolving some other assignment would validate a body this
     * test never built and the row would pass for the wrong reason.
     */
    private function servedBody(string $schemaPath): \stdClass
    {
        $body = json_decode($this->requestBody($this->requestUri($schemaPath)), false, 512, \JSON_THROW_ON_ERROR);
        static::assertInstanceOf(\stdClass::class, $body);

        static::assertSame(
            $this->ids->get('layout'),
            get_object_vars($body)['id'] ?? null,
            \sprintf('"%s" must serve the layout this fixture bound to its category.', $schemaPath),
        );

        return $body;
    }

    /**
     * One entry per leaf validation failure, each naming the JSON pointer into the body, the schema keyword
     * that rejected it and the message that keyword produced — so a future divergence reads as a specific
     * contradiction rather than as "the body does not validate".
     *
     * @return list<string>
     */
    private function schemaViolations(string $schemaPath, mixed $body): array
    {
        $result = $this->validator()->validate($body, self::SCHEMA_DOCUMENT_URI . $this->declaredResponseSchemaRef($schemaPath));

        $formatter = new ErrorFormatter();

        $violations = [];
        foreach (array_filter([$result->error()]) as $error) {
            /** @var array<string, list<string>> $keyed */
            $keyed = $formatter->formatKeyed(
                $error,
                static fn (ValidationError $leaf): string => \sprintf('[%s] %s', $leaf->keyword(), $formatter->formatErrorMessage($leaf)),
            );

            foreach ($keyed as $pointer => $messages) {
                foreach ($messages as $message) {
                    $violations[] = $pointer . ' ' . $message;
                }
            }
        }

        return $violations;
    }

    /**
     * The `$ref` the route's own 200 response entry declares. Reading it here rather than hard-coding a
     * component name is what ties the validation to the route: a route that stops declaring a JSON response
     * schema fails here instead of quietly validating against a schema nobody serves.
     */
    private function declaredResponseSchemaRef(string $schemaPath): string
    {
        $ref = $this->storeApiDocument()['paths'][$schemaPath]['get']['responses']['200']['content']['application/json']['schema']['$ref'] ?? null;

        static::assertIsString($ref, \sprintf('The Store API document declares no JSON 200 response schema for "%s".', $schemaPath));
        static::assertStringStartsWith('#/', $ref);

        return $ref;
    }

    /**
     * Registers the assembled document's `components` node, which is what every `#/components/...` pointer in a
     * content schema resolves through — the page schemas reach their node schemas that way, and the node
     * schemas reach themselves recursively.
     */
    private function validator(): Validator
    {
        $document = $this->storeApiDocument();
        static::assertArrayHasKey('components', $document);

        $raw = Helper::toJSON(['components' => $document['components']]);
        static::assertIsObject($raw);

        $validator = new Validator(null, 20, false);

        $resolver = $validator->resolver();
        static::assertNotNull($resolver);
        static::assertTrue($resolver->registerRaw($raw, self::SCHEMA_DOCUMENT_URI));

        return $validator;
    }

    /**
     * @return array<string, mixed>
     */
    private function storeApiDocument(): array
    {
        if ($this->storeApiDocument !== null) {
            return $this->storeApiDocument;
        }

        $generator = $this->getContainer()->get(StoreApiGenerator::class);

        return $this->storeApiDocument = $generator->generate(
            $this->getContainer()->get(SalesChannelDefinitionInstanceRegistry::class)->getDefinitions(),
            DefinitionService::STORE_API,
            DefinitionService::TYPE_JSON_API,
            null
        );
    }

    /**
     * Derived from the path key the schema hangs off, so the request and the schema cannot drift apart.
     */
    private function requestUri(string $schemaPath): string
    {
        return '/store-api' . str_replace('{path}', 'category/' . $this->ids->get('category'), $schemaPath);
    }

    private function requestBody(string $uri): string
    {
        $this->browser->request('GET', $uri);

        $response = $this->browser->getResponse();
        $content = (string) $response->getContent();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $content);

        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeAsArray(string $content): array
    {
        $body = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);

        return $body;
    }

    /**
     * A nested tree with element style on two nodes, a statically authored primitive value, and a loader-hydrated
     * media entity: every node carries at least one rendered property, so no element of this fixture stands in
     * for the empty case the other fixture exists to serve.
     */
    private function createPopulatedLayout(): void
    {
        $this->createMedia();

        $this->persistLayout([[
            'id' => $this->ids->get('root-grid'),
            'component' => 'Sw:Grid:Container',
            'properties' => [],
            'style' => ['test-responsive-integer' => ['xs' => 6]],
            'slots' => [
                'content' => [
                    [
                        'id' => $this->ids->get('text'),
                        'component' => 'Sw:Content:Text',
                        'properties' => ['text' => [Defaults::LANGUAGE_SYSTEM => self::TEXT_VALUE]],
                    ],
                    [
                        'id' => $this->ids->get('inner-grid'),
                        'component' => 'Sw:Grid:Container',
                        'properties' => [],
                        'style' => ['test-responsive-integer' => ['md' => 4]],
                        'slots' => [
                            'content' => [[
                                'id' => $this->ids->get('image'),
                                'component' => 'Sw:Media:Image',
                                'properties' => ['mediaId' => $this->ids->get('media')],
                                'dataRequirements' => [
                                    'media' => ['source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']],
                                ],
                            ]],
                        ],
                    ],
                ],
            ],
        ]]);
    }

    /**
     * A product listing over two products of the category, whose `product-card` slot holds a price display bound
     * to the current product by an item-scoped mapping, so the page renders one item overlay per product.
     */
    private function createItemValuedLayout(): void
    {
        $visibilities = array_map(
            static fn (string $salesChannelId): array => ['salesChannelId' => $salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            static::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM sales_channel'),
        );
        $products = [];
        foreach ([0, 1] as $index) {
            $products[] = [
                'id' => $this->ids->create('product-' . $index),
                'productNumber' => $this->ids->get('product-' . $index),
                'name' => 'Schema item product ' . $index,
                'active' => true,
                'stock' => 10,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15 + $index, 'net' => 10, 'linked' => false]],
                'tax' => ['id' => $this->ids->create('tax-' . $index), 'name' => 'schema-item-tax', 'taxRate' => 19],
                'visibilities' => $visibilities,
            ];
        }
        $this->repository('category.repository')->create([[
            'id' => $this->ids->create('category'),
            'name' => 'Content route schema item category',
            'active' => true,
            'products' => $products,
        ]], Context::createDefaultContext());

        $this->persistContentLayout($this->ids->get('layout'), self::LAYOUT_NAME, self::LAYOUT_VERSION, 'category', [[
            'id' => $this->ids->get('listing'),
            'component' => 'Sw:Product:Listing',
            'properties' => ['navigationId' => $this->ids->get('category')],
            'dataRequirements' => [
                'listing' => ['source' => 'product_listing', 'config' => ['property' => 'navigationId']],
            ],
            'slots' => [
                'product-card' => [[
                    'id' => $this->ids->get('item-price'),
                    'component' => 'Sw:Product:PriceDisplay',
                    'acceptsContext' => [
                        'product' => ['type' => 'single', 'required' => false, 'scope' => 'item', 'source' => ['type' => 'root', 'id' => 'product']],
                    ],
                ]],
            ],
        ]]);

        $this->repository('category_content_layout.repository')->create([[
            'id' => $this->ids->get('assignment'),
            'contentLayoutId' => $this->ids->get('layout'),
            'categoryId' => $this->ids->get('category'),
            'salesChannelId' => null,
        ]], Context::createDefaultContext());
    }

    /**
     * Both empty cases in one layout. The element declares no slots, no style, and its type seeds no default —
     * `Sw:Product:QuantitySelector` declares one property, an optional reference with no declared default — so
     * the write-boundary seeding adds no key and the element renders zero properties. Zero rendered properties
     * across the whole page is also what leaves the resolved-value index empty, which is what makes `data` and
     * `assignments` empty maps.
     *
     * The authored-null-survives-seeding axis is pinned at unit level by
     * {@see LayoutDefaultSeederTest::testKeepsAuthoredNull()} and is dropped here on purpose: a present `null`
     * on the translatable `Sw:Content:Text.text` is a 400 at the strict write, and that type declares no
     * other primitive.
     */
    private function createEmptyCaseLayout(): void
    {
        $this->persistLayout([[
            'id' => $this->ids->get('bare-element'),
            'component' => 'Sw:Product:QuantitySelector',
            'properties' => [],
        ]]);
    }

    /**
     * @param list<array<string, mixed>> $tree
     */
    private function persistLayout(array $tree): void
    {
        $this->createCategory();

        $this->persistContentLayout(
            $this->ids->get('layout'),
            self::LAYOUT_NAME,
            self::LAYOUT_VERSION,
            'category',
            $tree,
        );

        // Binds the layout to the category the request path names.
        $this->repository('category_content_layout.repository')->create([[
            'id' => $this->ids->get('assignment'),
            'contentLayoutId' => $this->ids->get('layout'),
            'categoryId' => $this->ids->get('category'),
            'salesChannelId' => null,
        ]], Context::createDefaultContext());
    }

    private function createCategory(): void
    {
        $this->createTestCategory($this->ids->create('category'), 'Content route schema category');
    }

    private function createMedia(): void
    {
        $this->repository('media.repository')->create([[
            'id' => $this->ids->create('media'),
            'fileName' => self::MEDIA_FILE_NAME,
            'fileExtension' => 'png',
            'mimeType' => 'image/png',
            'path' => self::MEDIA_PATH,
            'private' => false,
        ]], Context::createDefaultContext());
    }
}
