<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Storefront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mutation\LayoutMutation;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\InsertElement;
use Shopware\Core\Framework\ContentSystem\Mutation\PersistedLayoutMutator;
use Shopware\Core\Framework\ContentSystem\Mutation\PropertyMappingMutationFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\ContentLayoutFixtureBehaviour;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the authoring-to-render flow of the listing's repeated `product-card` slot in a category layout: content
 * authored into the slot through the persisted mutator renders once per product, and each cell shows the values of
 * its own product.
 *
 * Each case boots a fresh kernel before its render, because `TwigAppVariable::getRequest()` memoizes the first
 * `app.request` per container (see {@see ListingLayoutQueryParameterRenderTest}).
 *
 * @internal
 */
#[Package('framework')]
class ListingLayoutItemRenderTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const PRODUCT_COUNT = 2;

    private const FALLBACK_FILE_NAME = 'listing-item-fallback-media';

    private const LISTING_XPATH = '//div[@data-component="Sw:Product:Listing"]';

    /**
     * The grid cells of a listing, one per product: a slot with a single element renders it as the cell itself.
     */
    private const CELL_XPATH = './/div[contains(concat(" ", normalize-space(@class), " "), " sw-product-listing__grid ")]/div[contains(concat(" ", normalize-space(@class), " "), " sw-grid-container__inner ")]/*';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        KernelLifecycleManager::bootKernel();

        parent::setUp();

        $this->ids = new IdsCollection();
        $this->createCategoryWithProducts();
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('listingLayoutQueries')]
    #[TestDox('renders the card a freshly inserted listing brings like the built-in card, $_dataName')]
    public function testBroughtCardRendersLikeTheBuiltInCard(array $query, string $expectedLayoutClass): void
    {
        $this->persistLayout($this->listing(), $this->broughtListing());

        $html = $this->render($query);
        $listings = $this->query($html, self::LISTING_XPATH);
        static::assertCount(2, $listings, $html);
        $builtIn = $listings->item(0);
        $brought = $listings->item(1);
        static::assertInstanceOf(\DOMElement::class, $builtIn);
        static::assertInstanceOf(\DOMElement::class, $brought);

        $builtInCards = $this->cellsByProduct($builtIn);
        $broughtCards = $this->cellsByProduct($brought);
        static::assertEqualsCanonicalizing($this->productIds(), array_keys($builtInCards), $html);
        static::assertSame(array_keys($builtInCards), array_keys($broughtCards), $html);

        foreach ($builtInCards as $productId => $builtInCard) {
            static::assertStringContainsString($expectedLayoutClass, $builtInCard);
            static::assertSame(
                $this->withoutElementMarkers($builtInCard),
                $this->withoutElementMarkers($broughtCards[$productId]),
            );
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function listingLayoutQueries(): iterable
    {
        yield 'without listingLayout' => [[], 'is--layout-default'];
        yield 'with listingLayout horizontal' => [['listingLayout' => 'horizontal'], 'is--layout-horizontal'];
        yield 'with an empty listingLayout' => [['listingLayout' => ''], 'is--layout-default'];
    }

    #[TestDox('renders a product card placed in the product-card slot once per product, with the item token text of its footer-bottom slot')]
    public function testPlacedProductCardRendersTheProductOfEachCellWithItsFooterContent(): void
    {
        $this->persistLayout($this->listing());

        $inserted = $this->mutate($this->insert('Sw:Product:Card', $this->ids->get('listing'), 'product-card'));
        $card = $inserted->layout->find($this->ids->get('listing'))?->slots['product-card'][0] ?? null;
        static::assertNotNull($card);
        static::assertSame('Sw:Product:Card', $card->component);
        $this->assertItemScopedProductConsumer($card);

        $textId = $this->attachText('<p>Art. no. {{map:item@product.productNumber}}</p>', $card->id, 'footer-bottom');

        $cells = $this->cellsByProduct($this->renderedListing());
        static::assertEqualsCanonicalizing($this->productIds(), array_keys($cells));

        $position = 0;
        foreach ($cells as $productId => $cellHtml) {
            $cell = $this->parse($cellHtml);
            $renderedCard = $this->single($cell, '//*[contains(concat(" ", normalize-space(@class), " "), " sw-product-card ")]');
            static::assertSame($card->id, $renderedCard->getAttribute('data-element-id'));
            static::assertSame((string) $position++, $renderedCard->getAttribute('data-element-item'));

            $titleLink = $this->single($cell, '//*[contains(@class, "sw-product-card__title-link")]');
            static::assertSame($this->productName($productId), trim($titleLink->textContent));

            $footerText = $this->single($cell, '//*[contains(@class, "sw-product-card__footer")]//*[@data-element-id="' . $textId . '"]');
            static::assertSame('Art. no. ' . $this->productNumber($productId), trim($footerText->textContent));
            static::assertGreaterThan(
                strpos($cellHtml, 'sw-product-card-actions'),
                strpos($cellHtml, 'data-element-id="' . $textId . '"'),
                'The footer-bottom slot renders below the card actions.',
            );
        }
    }

    #[TestDox('renders inserted, explicitly mapped and token-bearing elements of a grid in the product-card slot with the product of each cell')]
    public function testItemMappedElementsInTheProductCardSlotRenderTheProductOfTheirCell(): void
    {
        $this->persistLayout($this->listing([
            'product-card' => [[
                'id' => $this->ids->create('grid'),
                'component' => 'Sw:Grid:Container',
            ]],
        ]));

        $this->mutate($this->insert('Sw:Product:PriceDisplay', $this->ids->get('grid'), 'content'));
        $inserted = $this->mutate($this->insert('Sw:Product:BuyButton', $this->ids->get('grid'), 'content'));
        $grid = $inserted->layout->find($this->ids->get('grid'));
        static::assertNotNull($grid);
        static::assertCount(2, $grid->slots['content']);
        foreach ($grid->slots['content'] as $element) {
            $this->assertItemScopedProductConsumer($element);
        }

        $imageId = $this->attachImageMappedToTheItemCover();
        $textId = $this->attachText(
            '<p>{{map:item@product.name}} – Art. no. {{map:item@product.productNumber}}</p>',
            $this->ids->get('grid'),
            'content',
        );

        $html = $this->render([]);
        static::assertStringNotContainsString('{{map:', $html);
        $listing = $this->query($html, self::LISTING_XPATH)->item(0);
        static::assertInstanceOf(\DOMElement::class, $listing, $html);

        $cells = $this->cellsByProduct($listing);
        static::assertEqualsCanonicalizing($this->productIds(), array_keys($cells), $html);

        foreach ($cells as $productId => $cellHtml) {
            $text = $this->parse($cellHtml)->textContent;

            static::assertMatchesRegularExpression('/\b' . $this->grossPrice($productId) . '[.,]00/', $text, 'price display');
            static::assertStringContainsString($this->coverFileName($productId), $cellHtml, 'mapped image');
            static::assertStringContainsString('data-element-id="' . $imageId . '"', $cellHtml);
            static::assertStringNotContainsString(self::FALLBACK_FILE_NAME, $cellHtml);
            static::assertStringContainsString('data-element-id="' . $textId . '"', $cellHtml);
            static::assertStringContainsString(
                $this->productName($productId) . ' – Art. no. ' . $this->productNumber($productId),
                $text,
                'item token text',
            );

            foreach ($this->productIds() as $otherProductId) {
                if ($otherProductId !== $productId) {
                    static::assertStringNotContainsString($this->coverFileName($otherProductId), $cellHtml);
                    static::assertStringNotContainsString($this->productNumber($otherProductId), $cellHtml);
                }
            }
        }
    }

    private function assertItemScopedProductConsumer(StoredElement $element): void
    {
        $consumer = $element->contextDefinitions->getAllConsumers()['product'] ?? null;
        static::assertNotNull($consumer, $element->component);
        static::assertSame(ConsumerScope::Item, $consumer->scope);
        static::assertSame(['type' => 'root', 'id' => 'product'], $consumer->source?->jsonSerialize());
    }

    /**
     * The image enters with an authored media because a layout write rejects a required media nothing fills; the
     * editor instead saves only after the mapping is made.
     */
    private function attachImageMappedToTheItemCover(): string
    {
        $this->repository('media.repository')->create([[
            'id' => $this->ids->create('fallback-media'),
            'fileName' => self::FALLBACK_FILE_NAME,
            'fileExtension' => 'png',
            'mimeType' => 'image/png',
            'path' => 'media/' . self::FALLBACK_FILE_NAME . '.png',
            'private' => false,
        ]], Context::createDefaultContext());

        $imageId = $this->mutate(new AttachElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            new StoredElement('image', 'Sw:Media:Image', properties: [
                'mediaId' => StoredValue::ofString($this->ids->get('fallback-media')),
            ]),
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $this->ids->get('grid'),
            slot: 'content',
        ))->affectedElementIds[0];

        $mapped = $this->mutate(static::getContainer()->get(PropertyMappingMutationFactory::class)->map(
            $imageId,
            'media',
            MappingSourceReference::root('product', 'cover'),
            ConsumerScope::Item,
        ));

        $consumer = $mapped->layout->find($imageId)?->contextDefinitions->getAllConsumers()['media'] ?? null;
        static::assertNotNull($consumer);
        static::assertSame(ConsumerScope::Item, $consumer->scope);
        static::assertSame(ContextType::Single, $consumer->type);
        static::assertSame(['type' => 'root', 'id' => 'product', 'path' => 'cover'], $consumer->source?->jsonSerialize());

        return $imageId;
    }

    /**
     * Attaches the text through the persisted mutator, as the editor saves it, so the layout write gate admits the token.
     */
    private function attachText(string $text, string $parentElementId, string $slot): string
    {
        return $this->mutate(new AttachElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            new StoredElement('text', 'Sw:Content:Text', properties: [
                'text' => StoredValue::ofMap([Defaults::LANGUAGE_SYSTEM => StoredValue::ofString($text)]),
            ]),
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $parentElementId,
            slot: $slot,
        ))->affectedElementIds[0];
    }

    private function insert(string $component, ?string $parentElementId = null, ?string $slot = null): InsertElement
    {
        return new InsertElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            $component,
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $parentElementId,
            slot: $slot,
        );
    }

    private function mutate(LayoutMutation $mutation): MutationResult
    {
        return static::getContainer()->get(PersistedLayoutMutator::class)->mutate(
            $this->ids->get('layout'),
            static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($this->ids->get('layout')),
            $mutation,
            Context::createDefaultContext(),
        )->mutation;
    }

    /**
     * @param array<string, string> $query
     */
    private function render(array $query): string
    {
        $response = $this->request('GET', 'content/category/' . $this->ids->get('category'), $query);

        $html = (string) $response->getContent();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $html);

        return $html;
    }

    private function renderedListing(): \DOMElement
    {
        $html = $this->render([]);
        $listing = $this->query($html, self::LISTING_XPATH)->item(0);
        static::assertInstanceOf(\DOMElement::class, $listing, $html);

        return $listing;
    }

    /**
     * The HTML of each grid cell in render order, keyed by the id of the product it shows.
     *
     * @return array<string, string>
     */
    private function cellsByProduct(\DOMElement $listing): array
    {
        static::assertNotNull($listing->ownerDocument);
        $cells = (new \DOMXPath($listing->ownerDocument))->query(self::CELL_XPATH, $listing);
        static::assertInstanceOf(\DOMNodeList::class, $cells);
        static::assertCount(self::PRODUCT_COUNT, $cells);

        $cellsByProduct = [];
        foreach ($cells as $cell) {
            static::assertInstanceOf(\DOMElement::class, $cell);
            $cellHtml = (string) $cell->ownerDocument?->saveHTML($cell);

            $productIds = array_values(array_filter(
                $this->productIds(),
                static fn (string $id): bool => str_contains($cellHtml, 'lineItems[' . $id . '][id]'),
            ));
            static::assertCount(1, $productIds, $cellHtml);

            $cellsByProduct[$productIds[0]] = $cellHtml;
        }

        return $cellsByProduct;
    }

    /**
     * Drops the markers `Slot.html.twig` adds to slot content.
     */
    private function withoutElementMarkers(string $html): string
    {
        return (string) preg_replace('/ data-element-(id|item)="[^"]*"/', '', $html);
    }

    /**
     * @return \DOMNodeList<\DOMNameSpaceNode|\DOMNode>
     */
    private function query(string $html, string $expression): \DOMNodeList
    {
        $nodes = (new \DOMXPath($this->parse($html)))->query($expression);
        static::assertInstanceOf(\DOMNodeList::class, $nodes);

        return $nodes;
    }

    private function parse(string $html): \DOMDocument
    {
        $document = new \DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        static::assertTrue($loaded);

        return $document;
    }

    private function single(\DOMDocument $document, string $expression): \DOMElement
    {
        $nodes = (new \DOMXPath($document))->query($expression);
        static::assertInstanceOf(\DOMNodeList::class, $nodes);
        static::assertCount(1, $nodes, $expression);

        $node = $nodes->item(0);
        static::assertInstanceOf(\DOMElement::class, $node);

        return $node;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $slots
     *
     * @return array<string, mixed>
     */
    private function listing(array $slots = []): array
    {
        $listing = [
            'id' => $this->ids->create('listing'),
            'component' => 'Sw:Product:Listing',
            'properties' => [
                'navigationId' => $this->ids->get('category'),
            ],
            'dataRequirements' => [
                'listing' => ['source' => 'product_listing', 'config' => ['property' => 'navigationId']],
            ],
        ];

        if ($slots !== []) {
            $listing['slots'] = $slots;
        }

        return $listing;
    }

    /**
     * A listing inserted as the editor inserts it, through the draft pipeline, so it brings its card.
     *
     * @return array<string, mixed>
     */
    private function broughtListing(): array
    {
        $result = static::getContainer()->get(MutationPipeline::class)->run(
            $this->insert('Sw:Product:Listing'),
            new StoredTree([], 'category'),
            static::getContainer()->get(RootSourceRegistry::class)->resolveGated('category', Context::createDefaultContext()),
        );

        $brought = $result->layout->roots[0];
        static::assertSame('Sw:Product:Card', ($brought->slots['product-card'][0] ?? null)?->component);

        return static::getContainer()->get(StoredElementCodec::class)->encode($brought);
    }

    /**
     * @param array<string, mixed> ...$roots
     */
    private function persistLayout(array ...$roots): void
    {
        $this->persistContentLayout($this->ids->create('layout'), 'listing-layout-item', '1.0.0', 'category', array_values($roots));

        $this->assignLayoutToCategory(
            $this->ids->create('assignment'),
            $this->ids->get('category'),
            $this->ids->get('layout'),
        );
    }

    private function createCategoryWithProducts(): void
    {
        $this->repository('category.repository')->create([[
            'id' => $this->ids->create('category'),
            'name' => 'Listing layout item category',
            'active' => true,
            'products' => $this->products(),
        ]], Context::createDefaultContext());
    }

    /**
     * @return list<string>
     */
    private function productIds(): array
    {
        return array_map(fn (int $index): string => $this->ids->get('product-' . $index), range(0, self::PRODUCT_COUNT - 1));
    }

    private function indexOf(string $productId): int
    {
        for ($index = 0; $index < self::PRODUCT_COUNT; ++$index) {
            if ($this->ids->get('product-' . $index) === $productId) {
                return $index;
            }
        }

        static::fail('Unknown product ' . $productId);
    }

    private function productName(string $productId): string
    {
        return 'Listing layout item product ' . $this->indexOf($productId);
    }

    private function productNumber(string $productId): string
    {
        return 'SW-ITEM-' . $this->indexOf($productId);
    }

    private function grossPrice(string $productId): int
    {
        return 15 + 10 * $this->indexOf($productId);
    }

    private function coverFileName(string $productId): string
    {
        return 'listing-item-cover-' . $productId;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function products(): array
    {
        $visibilities = array_map(
            static fn (string $salesChannelId): array => [
                'salesChannelId' => $salesChannelId,
                'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
            ],
            static::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM sales_channel'),
        );

        $products = [];

        for ($index = 0; $index < self::PRODUCT_COUNT; ++$index) {
            $id = $this->ids->create('product-' . $index);
            $coverId = $this->ids->create('cover-' . $index);

            $products[] = [
                'id' => $id,
                'productNumber' => $this->productNumber($id),
                'name' => $this->productName($id),
                'active' => true,
                'stock' => 10,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $this->grossPrice($id), 'net' => 10, 'linked' => false]],
                'tax' => ['id' => $this->ids->create('tax-' . $index), 'name' => 'listing-layout-item', 'taxRate' => 19],
                'manufacturer' => ['id' => $this->ids->create('manufacturer-' . $index), 'name' => 'listing-layout-item'],
                'visibilities' => $visibilities,
                'media' => [[
                    'id' => $coverId,
                    'position' => 0,
                    'media' => [
                        'id' => $this->ids->create('media-' . $index),
                        'fileName' => $this->coverFileName($id),
                        'fileExtension' => 'png',
                        'mimeType' => 'image/png',
                        'path' => 'media/' . $this->coverFileName($id) . '.png',
                        'private' => false,
                    ],
                ]],
                'coverId' => $coverId,
            ];
        }

        return $products;
    }
}
