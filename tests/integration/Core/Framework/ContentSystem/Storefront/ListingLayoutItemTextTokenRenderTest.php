<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Storefront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElement;
use Shopware\Core\Framework\ContentSystem\Mutation\PersistedLayoutMutator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\ContentLayoutFixtureBehaviour;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\SalesChannel\ContentRouteRenderingTest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the authoring-to-render flow of inline item tokens: a text attached to the listing's `product-card` slot of a
 * category layout, whose authored text mixes literal text with two `{{map:item@…}}` tokens, passes the write gate and
 * shows, on each rendered card, the name and product number of that card's product.
 * {@see ContentRouteRenderingTest::testItemTokenTextRendersPerItemInEveryFormat()} pins the escaping of the
 * interpolated values, because `sw_sanitize` in the text component decodes entities once before it purifies.
 *
 * A sibling of {@see ListingLayoutItemMappingRenderTest} for the same reason that class is a sibling of
 * {@see ListingLayoutDefaultPresentationRenderTest}: `TwigAppVariable::getRequest()` memoizes the first
 * `app.request` per container, so the class boots a fresh kernel before its one render.
 *
 * @internal
 */
#[Package('framework')]
class ListingLayoutItemTextTokenRenderTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const PRODUCT_COUNT = 2;

    private const AUTHORED_TEXT = '<p>{{map:item@product.name}} – Art. no. {{map:item@product.productNumber}}</p>';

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

    #[TestDox('renders a text with item tokens in the product-card slot with the name and product number of each card\'s product')]
    public function testTextWithItemTokensRendersTheValuesOfEachCardsProduct(): void
    {
        $textId = $this->attachText();

        $html = $this->render();
        $cards = $this->query($html, self::CARD_XPATH);
        static::assertCount(self::PRODUCT_COUNT, $cards, $html);
        static::assertStringNotContainsString('{{map:', $html);

        $renderedProducts = [];
        foreach ($cards as $card) {
            static::assertInstanceOf(\DOMElement::class, $card);
            $cardHtml = (string) $card->ownerDocument?->saveHTML($card);
            static::assertStringContainsString('data-element-id="' . $textId . '"', $cardHtml);

            $indexes = array_values(array_filter(
                range(0, self::PRODUCT_COUNT - 1),
                fn (int $index): bool => str_contains($card->textContent, $this->productName($index) . ' – Art. no. ' . $this->productNumber($index)),
            ));
            static::assertCount(1, $indexes, $cardHtml);
            $renderedProducts[] = $indexes[0];
        }

        static::assertEqualsCanonicalizing(range(0, self::PRODUCT_COUNT - 1), $renderedProducts);
    }

    private function attachText(): string
    {
        $result = static::getContainer()->get(PersistedLayoutMutator::class)->mutate(
            $this->ids->get('layout'),
            static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($this->ids->get('layout')),
            new AttachElement(
                static::getContainer()->get(ContentSystemElementTypeRegistry::class),
                new StoredElement('text', 'Sw:Content:Text', properties: [
                    'text' => StoredValue::ofMap([Defaults::LANGUAGE_SYSTEM => StoredValue::ofString(self::AUTHORED_TEXT)]),
                ]),
                static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
                static::getContainer()->get(BindingApplicator::class),
                parentElementId: $this->ids->get('grid'),
                slot: 'content',
            ),
            Context::createDefaultContext(),
        )->mutation;

        return $result->affectedElementIds[0];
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
        $this->persistContentLayout($this->ids->create('layout'), 'listing-layout-item-text-token', '1.0.0', 'category', [[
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
            'name' => 'Listing layout item text token category',
            'active' => true,
            'products' => $this->products(),
        ]], Context::createDefaultContext());
    }

    private function productName(int $index): string
    {
        return 'Socks & Shoes ' . $index;
    }

    private function productNumber(int $index): string
    {
        return 'SW-TOKEN-' . $index;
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
            $products[] = [
                'id' => $this->ids->create('product-' . $index),
                'productNumber' => $this->productNumber($index),
                'name' => $this->productName($index),
                'active' => true,
                'stock' => 10,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15 + $index, 'net' => 10, 'linked' => false]],
                'tax' => ['id' => $this->ids->create('tax-' . $index), 'name' => 'listing-layout-item-text-token', 'taxRate' => 19],
                'visibilities' => $visibilities,
            ];
        }

        return $products;
    }
}
