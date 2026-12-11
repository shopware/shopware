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
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\InsertElement;
use Shopware\Core\Framework\ContentSystem\Mutation\PersistedLayoutMutator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\ContentLayoutFixtureBehaviour;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins that the product card a freshly inserted product listing brings renders exactly like the listing's built-in
 * card for every value of the `listingLayout` query parameter: one category layout holds a listing with an empty
 * `product-card` slot and a listing inserted through the draft pipeline, and each product's card of the second listing
 * equals the built-in card of the first, apart from the element markers of slot content. A text with an item token
 * that the author adds to a slot of the brought card shows the value of each card's product.
 *
 * Each case boots a fresh kernel before its one render, because `TwigAppVariable::getRequest()` memoizes the first
 * `app.request` per container (see {@see ListingLayoutQueryParameterRenderTest}).
 *
 * @internal
 */
#[Package('framework')]
class ListingLayoutBroughtProductCardRenderTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const PRODUCT_COUNT = 2;

    private const LISTING_XPATH = '//div[@data-component="Sw:Product:Listing"]';

    private const CELL_XPATH = './/div[contains(concat(" ", normalize-space(@class), " "), " sw-product-listing__grid ")]/div[contains(concat(" ", normalize-space(@class), " "), " sw-grid-container__inner ")]/*';

    private IdsCollection $ids;

    private string $broughtCardId;

    protected function setUp(): void
    {
        KernelLifecycleManager::bootKernel();

        parent::setUp();

        $this->ids = new IdsCollection();
        $this->createCategoryWithProducts();
        $this->persistLayout();
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('listingLayoutQueries')]
    #[TestDox('renders the brought card of each product like the built-in card, $_dataName')]
    public function testBroughtCardRendersLikeTheBuiltInCard(array $query, string $expectedLayoutClass): void
    {
        $html = $this->render($query);

        $listings = $this->query($html, self::LISTING_XPATH);
        static::assertCount(2, $listings, $html);
        $builtIn = $listings->item(0);
        $brought = $listings->item(1);
        static::assertInstanceOf(\DOMElement::class, $builtIn);
        static::assertInstanceOf(\DOMElement::class, $brought);

        $builtInCards = $this->cardsByProduct($builtIn);
        $broughtCards = $this->cardsByProduct($brought);
        static::assertCount(self::PRODUCT_COUNT, $builtInCards, $html);
        static::assertSame(array_keys($builtInCards), array_keys($broughtCards), $html);

        foreach ($builtInCards as $productId => $builtInCard) {
            static::assertStringContainsString($expectedLayoutClass, $builtInCard);
            static::assertSame($builtInCard, $broughtCards[$productId]);
        }
    }

    #[TestDox('renders a text with an item token in a slot of the brought card with the value of each card\'s product')]
    public function testTextWithAnItemTokenInTheBroughtCardRendersPerProduct(): void
    {
        $this->attachTextToBroughtCard('<p>Art. no. {{map:item@product.productNumber}}</p>', 'body-top');

        $html = $this->render([]);
        static::assertStringNotContainsString('{{map:', $html);

        $brought = $this->query($html, self::LISTING_XPATH)->item(1);
        static::assertInstanceOf(\DOMElement::class, $brought, $html);

        $broughtCards = $this->cardsByProduct($brought);
        static::assertCount(self::PRODUCT_COUNT, $broughtCards, $html);

        foreach ($broughtCards as $productId => $card) {
            static::assertStringContainsString('Art. no. ' . $productId, $card);
            foreach (array_keys($broughtCards) as $otherProductId) {
                if ($otherProductId !== $productId) {
                    static::assertStringNotContainsString('Art. no. ' . $otherProductId, $card);
                }
            }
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

    /**
     * The HTML of each grid cell keyed by the id of the product it shows, without the markers `Slot.html.twig` adds
     * to slot content.
     *
     * @return array<string, string>
     */
    private function cardsByProduct(\DOMElement $listing): array
    {
        static::assertNotNull($listing->ownerDocument);
        $cells = (new \DOMXPath($listing->ownerDocument))->query(self::CELL_XPATH, $listing);
        static::assertInstanceOf(\DOMNodeList::class, $cells);

        $cards = [];
        foreach ($cells as $cell) {
            static::assertInstanceOf(\DOMElement::class, $cell);
            $cellHtml = (string) $cell->ownerDocument?->saveHTML($cell);

            $productIds = array_values(array_filter(
                array_map(fn (int $index): string => $this->ids->get('product-' . $index), range(0, self::PRODUCT_COUNT - 1)),
                static fn (string $id): bool => str_contains($cellHtml, 'lineItems[' . $id . '][id]'),
            ));
            static::assertCount(1, $productIds, $cellHtml);

            $cards[$productIds[0]] = (string) preg_replace('/ data-element-(id|item)="[^"]*"/', '', $cellHtml);
        }

        ksort($cards);

        return $cards;
    }

    /**
     * Attaches the text through the persisted mutator, as the editor saves it, so the layout write gate admits the token.
     */
    private function attachTextToBroughtCard(string $text, string $slot): void
    {
        static::getContainer()->get(PersistedLayoutMutator::class)->mutate(
            $this->ids->get('layout'),
            static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($this->ids->get('layout')),
            new AttachElement(
                static::getContainer()->get(ContentSystemElementTypeRegistry::class),
                new StoredElement('text', 'Sw:Content:Text', properties: [
                    'text' => StoredValue::ofMap([Defaults::LANGUAGE_SYSTEM => StoredValue::ofString($text)]),
                ]),
                static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
                static::getContainer()->get(BindingApplicator::class),
                parentElementId: $this->broughtCardId,
                slot: $slot,
            ),
            Context::createDefaultContext(),
        );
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

    /**
     * @return \DOMNodeList<\DOMNameSpaceNode|\DOMNode>
     */
    private function query(string $html, string $expression): \DOMNodeList
    {
        $document = new \DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        static::assertTrue($loaded);

        $nodes = (new \DOMXPath($document))->query($expression);
        static::assertInstanceOf(\DOMNodeList::class, $nodes);

        return $nodes;
    }

    /**
     * The second listing is inserted as the editor inserts it, through the draft pipeline, so it brings its card.
     */
    private function persistLayout(): void
    {
        $context = Context::createDefaultContext();
        $result = static::getContainer()->get(MutationPipeline::class)->run(
            new InsertElement(
                static::getContainer()->get(ContentSystemElementTypeRegistry::class),
                'Sw:Product:Listing',
                static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
                static::getContainer()->get(BindingApplicator::class),
            ),
            new StoredTree([], 'category'),
            static::getContainer()->get(RootSourceRegistry::class)->resolveGated('category', $context),
        );
        $brought = $result->layout->roots[0];
        $card = $brought->slots['product-card'][0] ?? null;
        static::assertNotNull($card);
        static::assertSame('Sw:Product:Card', $card->component);
        $this->broughtCardId = $card->id;

        $this->persistContentLayout($this->ids->create('layout'), 'listing-layout-brought-product-card', '1.0.0', 'category', [
            [
                'id' => $this->ids->create('listing'),
                'component' => 'Sw:Product:Listing',
                'properties' => [
                    'navigationId' => $this->ids->get('category'),
                ],
                'dataRequirements' => [
                    'listing' => ['source' => 'product_listing', 'config' => ['property' => 'navigationId']],
                ],
            ],
            static::getContainer()->get(StoredElementCodec::class)->encode($brought),
        ]);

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
            'name' => 'Listing layout category',
            'active' => true,
            'products' => $this->products(),
        ]], Context::createDefaultContext());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function products(): array
    {
        $salesChannelIds = static::getContainer()->get(Connection::class)
            ->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM sales_channel');

        $visibilities = array_map(
            static fn (string $salesChannelId): array => [
                'salesChannelId' => $salesChannelId,
                'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
            ],
            $salesChannelIds
        );

        $products = [];

        for ($index = 0; $index < self::PRODUCT_COUNT; ++$index) {
            $id = $this->ids->create('product-' . $index);

            $products[] = [
                'id' => $id,
                'productNumber' => $id,
                'name' => 'Listing layout product ' . $index,
                'active' => true,
                'stock' => 10,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false]],
                'tax' => ['id' => $this->ids->create('tax-' . $index), 'name' => 'listing-layout', 'taxRate' => 19],
                'manufacturer' => ['id' => $this->ids->create('manufacturer-' . $index), 'name' => 'listing-layout'],
                'visibilities' => $visibilities,
            ];
        }

        return $products;
    }
}
