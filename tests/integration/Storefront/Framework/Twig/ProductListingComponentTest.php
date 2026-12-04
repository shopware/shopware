<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerCollection;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingCollection;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElement;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\EntityResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * @internal
 */
#[Package('discovery')]
class ProductListingComponentTest extends TestCase
{
    use IntegrationTestBehaviour;

    /**
     * The component reads `app.request` for the layout query parameter, which throws without a request
     * on the stack.
     */
    protected function setUp(): void
    {
        $this->requestStack()->push(new Request());
    }

    protected function tearDown(): void
    {
        $this->requestStack()->pop();
    }

    /**
     * Filters are a separate Sw:Filter:Panel element, so the listing can sit in one grid column with the panel
     * in another without rendering a second panel of its own.
     */
    public function testRendersNoFilterUiOfItsOwn(): void
    {
        $html = $this->render(['listing' => $this->listing()]);

        static::assertStringContainsString('data-component="Sw:Product:Listing"', $html);
        static::assertStringNotContainsString('data-component="Sw:Filter:Panel"', $html);
        static::assertStringNotContainsString('data-component="Sw:Filter:ActiveFilters"', $html);
    }

    public function testRendersDefaultAndConfiguredGridColumns(): void
    {
        $emptyListing = $this->productGridStyle($this->render(['listing' => $this->listing()]));
        static::assertStringContainsString('--sw-grid-columns-lg: minmax(0, 1fr);', $emptyListing);

        $populatedListing = $this->productGridStyle($this->render(['listing' => $this->listing(42)]));
        static::assertStringContainsString(
            '--sw-grid-columns-lg: minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1fr);',
            $populatedListing,
        );
    }

    /**
     * The type must declare exactly the slots the template renders: an undeclared slot offers no drop target
     * in Studio, and a declared slot the template does not render silently swallows whatever is placed into it.
     */
    public function testDeclaresTheFiltersPanelProductGridAndPaginationSlots(): void
    {
        $types = static::getContainer()->get(ContentSystemElementTypeRegistry::class);
        static::assertInstanceOf(AbstractContentSystemElementTypeRegistry::class, $types);

        $slots = array_map(
            static fn (SlotSpecification $slot): string => $slot->name(),
            $types->get('Sw:Product:Listing')->slots()
        );

        static::assertSame([
            'filters-panel',
            'product-grid',
            'product-card',
            'pagination',
        ], $slots);
    }

    /**
     * The sorting select and the layout switch belong to the listing, as they did in the CMS listing element,
     * so the result count sits with them rather than in the filter panel.
     */
    public function testRendersTheSortingActionsAndResultCount(): void
    {
        $html = $this->render(['listing' => $this->listing(42)]);

        static::assertStringContainsString('sw-product-listing__actions', $html);
        static::assertStringContainsString('data-component="Sw:Product:Sorting"', $html);
        static::assertStringContainsString('Price ascending', $html);
        static::assertStringContainsString('data-component="Sw:Product:LayoutSwitch"', $html);
        static::assertStringContainsString('42', $html);
    }

    /**
     * One toggle off per render: turning both off at once would still pass if the layout switch were guarded
     * by `showSorting`.
     */
    public function testEachActionToggleHidesOnlyItsOwnControl(): void
    {
        $withoutSorting = $this->render(['listing' => $this->listing(42), 'showSorting' => false]);

        static::assertStringNotContainsString('data-component="Sw:Product:Sorting"', $withoutSorting);
        static::assertStringContainsString('data-component="Sw:Product:LayoutSwitch"', $withoutSorting);

        $withoutLayoutSwitch = $this->render(['listing' => $this->listing(42), 'showLayoutSwitch' => false]);

        static::assertStringContainsString('data-component="Sw:Product:Sorting"', $withoutLayoutSwitch);
        static::assertStringNotContainsString('data-component="Sw:Product:LayoutSwitch"', $withoutLayoutSwitch);
    }

    /**
     * The listing's slots reach the product-card slot only through the outer scope of the grid container, whose own
     * `slots` prop shadows them inside its content block.
     */
    public function testRendersTheProductCardSlotOncePerProductInOneGridCellEach(): void
    {
        $html = $this->render([
            'listing' => $this->listing(3, 3),
            'slots' => [
                'product-card' => [
                    new RenderedElement('box-image', 'Sw:Content:Text', ['text' => '<p>Image</p>']),
                    new RenderedElement('box-price', 'Sw:Content:Text', ['text' => '<p>Price</p>']),
                ],
            ],
        ]);

        $cells = $this->productGridCells($html);
        static::assertCount(3, $cells);

        foreach ($cells as $index => $cell) {
            static::assertSame(['sw-product-listing__product-card'], $this->classTokens($cell));

            $instances = [];
            foreach ($cell->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $instances[] = [$child->getAttribute('data-element-id'), $child->getAttribute('data-element-item')];
                }
            }

            static::assertSame([['box-image', (string) $index], ['box-price', (string) $index]], $instances);
        }
    }

    /**
     * A single element is the grid cell itself, as the built-in card is, so a product card in the slot lays out
     * like the built-in one.
     */
    public function testRendersASingleProductCardSlotElementAsTheGridCellItself(): void
    {
        $html = $this->render([
            'listing' => $this->listing(3, 3),
            'slots' => [
                'product-card' => [new RenderedElement('card-text', 'Sw:Content:Text', ['text' => '<p>Card</p>'])],
            ],
        ]);

        $cells = $this->productGridCells($html);
        static::assertCount(3, $cells);
        static::assertStringNotContainsString('sw-product-listing__product-card', $html);

        foreach ($cells as $index => $cell) {
            static::assertSame('card-text', $cell->getAttribute('data-element-id'));
            static::assertSame((string) $index, $cell->getAttribute('data-element-item'));
        }
    }

    /**
     * Each item renders its own overlay, also for an element nested in a container inside the slot: the slot hands
     * the container an element already specialized to the item, so the nested slot needs no item index of its own.
     */
    public function testRendersTheItemValuesOfEachProductInItsOwnCard(): void
    {
        $perItem = static fn (string $prefix): array => [
            ['text' => '<p>' . $prefix . ' 0</p>'],
            ['text' => '<p>' . $prefix . ' 1</p>'],
            ['text' => '<p>' . $prefix . ' 2</p>'],
        ];

        $html = $this->render([
            'listing' => $this->listing(3, 3),
            'slots' => [
                'product-card' => [
                    new RenderedElement('box-name', 'Sw:Content:Text', itemProperties: $perItem('Name')),
                    new RenderedElement('box-grid', 'Sw:Grid:Container', slots: [
                        'content' => [new RenderedElement('box-price', 'Sw:Content:Text', ['text' => '<p>Shared</p>'], itemProperties: $perItem('Price'))],
                    ]),
                ],
            ],
        ]);

        $cells = $this->productGridCells($html);
        static::assertCount(3, $cells);

        foreach ($cells as $index => $cell) {
            $text = preg_replace('/\s+/', ' ', trim($cell->textContent));
            static::assertSame(\sprintf('Name %d Price %d', $index, $index), $text);
        }
    }

    private function requestStack(): RequestStack
    {
        $requestStack = static::getContainer()->get('request_stack');
        static::assertInstanceOf(RequestStack::class, $requestStack);

        return $requestStack;
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(array $props): string
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        return $twig
            ->createTemplate('{{ component(\'Sw:Product:Listing\', props) }}')
            ->render(['props' => $props]);
    }

    /**
     * The actions bar and the pagination are grid containers too, so only the product grid's own inner node
     * tells which columns the listing renders.
     */
    private function productGridStyle(string $html): string
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
        libxml_clear_errors();

        $inner = (new \DOMXPath($document))->query(
            '//*[contains(concat(" ", normalize-space(@class), " "), " sw-product-listing__grid ")]'
            . '/*[contains(concat(" ", normalize-space(@class), " "), " sw-grid-container__inner ")]'
        );
        static::assertInstanceOf(\DOMNodeList::class, $inner);
        static::assertCount(1, $inner);

        $node = $inner->item(0);
        static::assertInstanceOf(\DOMElement::class, $node);

        return $node->getAttribute('style');
    }

    /**
     * @return list<\DOMElement>
     */
    private function productGridCells(string $html): array
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
        libxml_clear_errors();

        $cells = (new \DOMXPath($document))->query(
            '//*[contains(concat(" ", normalize-space(@class), " "), " sw-product-listing__grid ")]'
            . '/*[contains(concat(" ", normalize-space(@class), " "), " sw-grid-container__inner ")]/*'
        );
        static::assertInstanceOf(\DOMNodeList::class, $cells);

        $elements = [];
        foreach ($cells as $cell) {
            static::assertInstanceOf(\DOMElement::class, $cell);
            $elements[] = $cell;
        }

        return $elements;
    }

    /**
     * @return list<string>
     */
    private function classTokens(\DOMElement $element): array
    {
        return array_values(array_filter(explode(' ', $element->getAttribute('class'))));
    }

    private function listing(int $total = 0, int $productCount = 0): ProductListingResult
    {
        $products = new ProductCollection();
        for ($index = 0; $index < $productCount; ++$index) {
            $product = new SalesChannelProductEntity();
            $product->setId(Uuid::randomHex());
            $product->setTranslated(['name' => 'Product ' . $index]);
            $products->add($product);
        }

        $manufacturer = new ProductManufacturerEntity();
        $manufacturer->setId(Uuid::randomHex());
        $manufacturer->setTranslated(['name' => 'Shopware AG']);

        $aggregations = new AggregationResultCollection([
            new EntityResult('manufacturer', new ProductManufacturerCollection([$manufacturer])),
        ]);

        $result = new EntitySearchResult(
            ProductDefinition::ENTITY_NAME,
            $total,
            $products,
            $aggregations,
            new Criteria(),
            Context::createDefaultContext()
        );

        $sorting = new ProductSortingEntity();
        $sorting->setId(Uuid::randomHex());
        $sorting->setKey('price-asc');
        $sorting->setTranslated(['label' => 'Price ascending']);

        $listing = ProductListingResult::createFrom($result);
        $listing->setAvailableSortings(new ProductSortingCollection([$sorting]));

        return $listing;
    }
}
