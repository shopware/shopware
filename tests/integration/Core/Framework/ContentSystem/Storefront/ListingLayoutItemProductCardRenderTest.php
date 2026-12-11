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
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\LayoutMutation;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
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
 * Pins the authoring-to-render flow of a component with its own slots inside a repeated slot: a product card inserted
 * into the listing's `product-card` slot of a category layout receives its default mapping as an item-scoped mapping,
 * a text with an item token attached to the card's `footer-bottom` slot passes the write gate, and each rendered cell
 * then shows one standard card of its own product with that product's number below the card actions.
 *
 * A sibling of {@see ListingLayoutItemMappingRenderTest} for the same reason that class is a sibling of
 * {@see ListingLayoutDefaultPresentationRenderTest}: `TwigAppVariable::getRequest()` memoizes the first `app.request`
 * per container, so the class boots a fresh kernel before its one render.
 *
 * @internal
 */
#[Package('framework')]
class ListingLayoutItemProductCardRenderTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const PRODUCT_COUNT = 2;

    private const AUTHORED_TEXT = '<p>Art. no. {{map:item@product.productNumber}}</p>';

    /**
     * The grid cells of the listing, one per product: a slot with a single element renders it as the cell itself.
     */
    private const CELL_XPATH = '//div[contains(concat(" ", normalize-space(@class), " "), " sw-product-listing__grid ")]/div[contains(concat(" ", normalize-space(@class), " "), " sw-grid-container__inner ")]/*';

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

    #[TestDox('renders a product card placed in the product-card slot once per product, with the item token text of its footer-bottom slot')]
    public function testPlacedProductCardRendersTheProductOfEachCellWithItsFooterContent(): void
    {
        $cardId = $this->insertCard();
        $textId = $this->attachTextToCardFooter($cardId);

        $cells = $this->query($this->render(), self::CELL_XPATH);
        static::assertCount(self::PRODUCT_COUNT, $cells);

        $renderedProducts = [];
        foreach ($cells as $index => $cell) {
            static::assertInstanceOf(\DOMElement::class, $cell);
            $cellHtml = (string) $cell->ownerDocument?->saveHTML($cell);

            $card = $this->single($cell, 'descendant-or-self::*[contains(concat(" ", normalize-space(@class), " "), " sw-product-card ")]');
            static::assertSame($cardId, $card->getAttribute('data-element-id'));
            static::assertSame((string) $index, $card->getAttribute('data-element-item'));

            $productIndexes = array_values(array_filter(
                range(0, self::PRODUCT_COUNT - 1),
                fn (int $productIndex): bool => str_contains($cellHtml, 'lineItems[' . $this->ids->get('product-' . $productIndex) . '][id]'),
            ));
            static::assertCount(1, $productIndexes, $cellHtml);
            $productIndex = $productIndexes[0];

            $titleLink = $this->single($card, './/*[contains(@class, "sw-product-card__title-link")]');
            static::assertSame($this->productName($productIndex), trim($titleLink->textContent));

            $footerText = $this->single($card, './/*[contains(@class, "sw-product-card__footer")]//*[@data-element-id="' . $textId . '"]');
            static::assertSame('Art. no. ' . $this->productNumber($productIndex), trim($footerText->textContent));
            static::assertGreaterThan(
                strpos($cellHtml, 'sw-product-card-actions'),
                strpos($cellHtml, 'data-element-id="' . $textId . '"'),
                'The footer-bottom slot renders below the card actions.',
            );

            $renderedProducts[] = $productIndex;
        }

        static::assertEqualsCanonicalizing(range(0, self::PRODUCT_COUNT - 1), $renderedProducts);
    }

    private function insertCard(): string
    {
        $result = $this->mutate(new InsertElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            'Sw:Product:Card',
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $this->ids->get('listing'),
            slot: 'product-card',
        ));

        $listing = $result->layout->find($this->ids->get('listing'));
        static::assertNotNull($listing);
        static::assertCount(1, $listing->slots['product-card']);
        $card = $listing->slots['product-card'][0];
        static::assertSame('Sw:Product:Card', $card->component);

        $consumer = $card->contextDefinitions->getAllConsumers()['product'] ?? null;
        static::assertNotNull($consumer);
        static::assertSame(ConsumerScope::Item, $consumer->scope);
        static::assertSame(['type' => 'root', 'id' => 'product'], $consumer->source?->jsonSerialize());

        return $card->id;
    }

    private function attachTextToCardFooter(string $cardId): string
    {
        $result = $this->mutate(new AttachElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            new StoredElement('text', 'Sw:Content:Text', properties: [
                'text' => StoredValue::ofMap([Defaults::LANGUAGE_SYSTEM => StoredValue::ofString(self::AUTHORED_TEXT)]),
            ]),
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $cardId,
            slot: 'footer-bottom',
        ));

        return $result->affectedElementIds[0];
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

    private function single(\DOMElement $context, string $expression): \DOMElement
    {
        static::assertNotNull($context->ownerDocument);

        $nodes = (new \DOMXPath($context->ownerDocument))->query($expression, $context);
        static::assertInstanceOf(\DOMNodeList::class, $nodes);
        static::assertCount(1, $nodes, $expression);

        $node = $nodes->item(0);
        static::assertInstanceOf(\DOMElement::class, $node);

        return $node;
    }

    private function persistLayout(): void
    {
        $this->persistContentLayout($this->ids->create('layout'), 'listing-layout-item-product-card', '1.0.0', 'category', [[
            'id' => $this->ids->create('listing'),
            'component' => 'Sw:Product:Listing',
            'properties' => [
                'navigationId' => $this->ids->get('category'),
            ],
            'dataRequirements' => [
                'listing' => ['source' => 'product_listing', 'config' => ['property' => 'navigationId']],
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
            'name' => 'Listing layout item product card category',
            'active' => true,
            'products' => $this->products(),
        ]], Context::createDefaultContext());
    }

    private function productName(int $index): string
    {
        return 'Listing layout item product card ' . $index;
    }

    private function productNumber(int $index): string
    {
        return 'SW-CARD-' . $index;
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
                'tax' => ['id' => $this->ids->create('tax-' . $index), 'name' => 'listing-layout-item-product-card', 'taxRate' => 19],
                'visibilities' => $visibilities,
            ];
        }

        return $products;
    }
}
