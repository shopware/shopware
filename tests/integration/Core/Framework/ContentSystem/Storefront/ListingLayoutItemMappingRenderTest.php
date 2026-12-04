<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Storefront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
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
 * Pins the authoring-to-render flow of a repeated slot: a price display and a buy button inserted into a grid
 * container inside the listing's `product-card` slot of a category layout receive their default mapping as an
 * item-scoped mapping, and each rendered card then shows the price and the buy form of its own product.
 *
 * A sibling of {@see ListingLayoutDefaultPresentationRenderTest} for the same reason that class is a sibling of
 * {@see ListingLayoutQueryParameterRenderTest}: `TwigAppVariable::getRequest()` memoizes the first `app.request`
 * per container, so the class boots a fresh kernel before its one render.
 *
 * @internal
 */
#[Package('framework')]
class ListingLayoutItemMappingRenderTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const PRODUCT_COUNT = 2;

    /**
     * The grid cells of the listing, one per product: a slot with a single element renders it as the cell itself.
     */
    private const CARD_XPATH = '//div[contains(concat(" ", normalize-space(@class), " "), " sw-product-listing__grid ")]/div[contains(concat(" ", normalize-space(@class), " "), " sw-grid-container__inner ")]/*';

    private IdsCollection $ids;

    private static bool $kernelBooted = false;

    protected function setUp(): void
    {
        if (!self::$kernelBooted) {
            KernelLifecycleManager::bootKernel();
            self::$kernelBooted = true;
        }

        parent::setUp();

        $this->ids = new IdsCollection();
        $this->createCategoryWithProducts();
        $this->persistLayout();
    }

    #[TestDox('seeds item mappings on insertion into the product-card slot and renders each card with its own product')]
    public function testInsertedProductElementsRenderTheProductOfTheirCard(): void
    {
        $this->insert('Sw:Product:PriceDisplay');
        $result = $this->insert('Sw:Product:BuyButton');

        $grid = $result->layout->find($this->ids->get('grid'));
        static::assertNotNull($grid);
        foreach ($grid->slots['content'] as $inserted) {
            $consumer = $inserted->contextDefinitions->getAllConsumers()['product'] ?? null;
            static::assertNotNull($consumer, $inserted->component);
            static::assertSame(ConsumerScope::Item, $consumer->scope);
            static::assertSame(['type' => 'root', 'id' => 'product'], $consumer->source?->jsonSerialize());
        }

        $html = $this->render();
        $cards = $this->query($html, self::CARD_XPATH);
        static::assertCount(self::PRODUCT_COUNT, $cards, $html);

        $renderedProducts = [];
        foreach ($cards as $card) {
            static::assertInstanceOf(\DOMElement::class, $card);
            $cardHtml = (string) $card->ownerDocument?->saveHTML($card);

            $productIds = array_values(array_filter(
                $this->productIds(),
                static fn (string $id): bool => str_contains($cardHtml, 'lineItems[' . $id . '][id]'),
            ));
            static::assertCount(1, $productIds, $cardHtml);

            $index = array_search($productIds[0], $this->productIds(), true);
            static::assertMatchesRegularExpression('/\b' . $this->grossPrice((int) $index) . '[.,]00/', $card->textContent);
            $renderedProducts[] = $productIds[0];
        }

        static::assertEqualsCanonicalizing($this->productIds(), $renderedProducts);
    }

    private function insert(string $type): MutationResult
    {
        $mutator = static::getContainer()->get(PersistedLayoutMutator::class);

        return $mutator->mutate(
            $this->ids->get('layout'),
            static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($this->ids->get('layout')),
            new InsertElement(
                static::getContainer()->get(ContentSystemElementTypeRegistry::class),
                $type,
                static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
                static::getContainer()->get(BindingApplicator::class),
                parentElementId: $this->ids->get('grid'),
                slot: 'content',
            ),
            Context::createDefaultContext(),
        )->mutation;
    }

    private function render(): string
    {
        $response = $this->request('GET', 'content/category/' . $this->ids->get('category'), []);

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

    private function persistLayout(): void
    {
        $this->persistContentLayout($this->ids->create('layout'), 'listing-layout-item-mapping', '1.0.0', 'category', [[
            'id' => $this->ids->create('listing'),
            'component' => 'Sw:Product:Listing',
            'properties' => [
                'navigationId' => $this->ids->get('category'),
            ],
            'dataRequirements' => [
                'listing' => ['source' => 'product_listing', 'config' => ['property' => 'navigationId']],
            ],
            'slots' => [
                'product-card' => [[
                    'id' => $this->ids->create('grid'),
                    'component' => 'Sw:Grid:Container',
                ]],
            ],
        ]]);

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
            'name' => 'Listing layout item mapping category',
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

    private function grossPrice(int $index): int
    {
        return 15 + 10 * $index;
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
                'name' => 'Listing layout item mapping product ' . $index,
                'active' => true,
                'stock' => 10,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $this->grossPrice($index), 'net' => 10, 'linked' => false]],
                'tax' => ['id' => $this->ids->create('tax-' . $index), 'name' => 'listing-layout-item-mapping', 'taxRate' => 19],
                'manufacturer' => ['id' => $this->ids->create('manufacturer-' . $index), 'name' => 'listing-layout-item-mapping'],
                'visibilities' => $visibilities,
            ];
        }

        return $products;
    }
}
