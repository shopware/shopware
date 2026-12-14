<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Storefront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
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
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElement;
use Shopware\Core\Framework\ContentSystem\SalesChannel\AbstractContentRoute;
use Shopware\Core\Framework\ContentSystem\SalesChannel\ContentRouteResponse;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\ContentLayoutFixtureBehaviour;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the authoring-to-render flow of product cards in a category layout.
 *
 * The product slider loads the products of its repeated `product-card` slot itself. A slider inserted into the layout
 * is saved with selected products, a product card inserted into its `product-card` slot receives its default mapping
 * as an item-scoped mapping, and a text with an item token beside the card and one in the card's `footer-bottom` slot
 * pass the write gate. Each rendered slider item then shows one standard card of its own product with that product's
 * name and number.
 *
 * The slider is inserted through the insert operation, so its data requirement comes from the type declaration, and
 * saved with its selected product ids like an editor save, through the DAL write; everything placed into it then goes
 * through the persisted mutation path.
 *
 * Outside a repeated slot, a card whose product an author selects manually loads that product with the groups of its
 * variant options, which the listing provides for its own cards but the entity loader loads only when the card's
 * declared binding asks for it.
 *
 * @internal
 */
#[Package('framework')]
class ProductCardRenderTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const PRODUCT_KEYS = ['variant', 'product-0', 'product-1'];

    private const ITEM_XPATH = '//*[contains(concat(" ", normalize-space(@class), " "), " sw-product-slider__item ")]';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ids = new IdsCollection();
        $this->createTestCategory($this->ids->create('category'), 'Product card render category');
        $this->createProducts();
        $this->persistLayout();
    }

    #[TestDox('renders the default card of each selected product without a variant summary while the product-card slot is empty, and the card a freshly inserted slider brings like it')]
    public function testEmptySlotRendersTheDefaultCardAndABroughtCardRendersLikeIt(): void
    {
        $emptySliderId = $this->insertSliderWithSelectedProducts();
        $broughtSliderId = $this->insertSliderWithBroughtCard();

        $html = $this->render();
        foreach ($this->query($html, '//*[@data-element-id="' . $emptySliderId . '"]' . self::ITEM_XPATH) as $item) {
            static::assertInstanceOf(\DOMElement::class, $item);
            $card = $this->single($item, './*[contains(concat(" ", normalize-space(@class), " "), " sw-product-card ")]');
            static::assertFalse($card->hasAttribute('data-element-id'));
            $this->assertNoVariantSummary($item);
        }

        $defaultCards = $this->cardsByProduct($html, $emptySliderId);
        $broughtCards = $this->cardsByProduct($html, $broughtSliderId);

        $productKeys = self::PRODUCT_KEYS;
        sort($productKeys);
        static::assertSame($productKeys, array_keys($defaultCards), $html);
        static::assertSame($defaultCards, $broughtCards);
    }

    #[TestDox('renders a product card placed in the product-card slot once per selected product, with the item token texts beside and inside it')]
    public function testPlacedProductCardRendersTheProductOfEachSliderItem(): void
    {
        $sliderId = $this->insertSliderWithSelectedProducts();
        $cardId = $this->insertCard($sliderId, 'product-card');
        $this->assertItemScopedProductConsumer($cardId);
        $footerTextId = $this->attachText($cardId, 'footer-bottom', '<p>Art. no. {{map:item@product.productNumber}}</p>');
        $nameTextId = $this->attachText($sliderId, 'product-card', '<p>Box of {{map:item@product.name}}</p>');

        $items = $this->query($this->render(), self::ITEM_XPATH);
        static::assertCount(\count(self::PRODUCT_KEYS), $items);

        $renderedProducts = [];
        foreach ($items as $index => $item) {
            static::assertInstanceOf(\DOMElement::class, $item);
            $productKey = $this->productKeyOf($item);

            $topLevel = [];
            foreach ($item->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $topLevel[] = [$child->getAttribute('data-element-id'), $child->getAttribute('data-element-item')];
                }
            }
            static::assertSame([[$cardId, (string) $index], [$nameTextId, (string) $index]], $topLevel);

            $card = $this->single($item, './*[@data-element-id="' . $cardId . '"]');
            static::assertContains('sw-product-card', explode(' ', $card->getAttribute('class')));
            static::assertSame(
                $this->productName($productKey),
                trim($this->single($card, './/*[contains(@class, "sw-product-card__title-link")]')->textContent),
            );
            static::assertSame(
                'Art. no. ' . $this->productNumber($productKey),
                trim($this->single($card, './/*[contains(@class, "sw-product-card__footer")]//*[@data-element-id="' . $footerTextId . '"]')->textContent),
            );
            static::assertSame(
                'Box of ' . $this->productName($productKey),
                trim($this->single($item, './*[@data-element-id="' . $nameTextId . '"]')->textContent),
            );

            $this->assertNoVariantSummary($item);

            $renderedProducts[] = $productKey;
        }

        static::assertEqualsCanonicalizing(self::PRODUCT_KEYS, $renderedProducts);
    }

    /**
     * Which candidates of the product catalogue have a value inside a slider item depends on what the slider's
     * loader loads, which differs from the listing: the scalars, the cover and the calculated prices resolve;
     * `product.media` resolves to no value, and without the option groups no product has a variation.
     */
    #[TestDox('resolves the item candidates against the products the slider loads itself')]
    public function testItemCandidatesResolveAgainstTheProductsTheSliderLoads(): void
    {
        $sliderId = $this->insertSliderWithSelectedProducts();
        $cardId = $this->insertCard($sliderId, 'product-card');
        $textId = $this->attachText(
            $sliderId,
            'product-card',
            '<p>{{map:item@product.name}}|{{map:item@product.productNumber}}|{{map:item@product.description}}|{{map:item@product.metaTitle}}|{{map:item@product.keywords}}</p>',
        );
        $imageId = $this->attachMappedImage($sliderId, MappingSourceReference::root('product', 'cover'));
        $galleryId = $this->attachMappedGallery($sliderId);

        $slider = $this->renderedSlider();
        $products = $slider->properties['products'] ?? null;
        static::assertIsIterable($products);
        $selectedOrder = [];
        foreach ($products as $product) {
            static::assertInstanceOf(SalesChannelProductEntity::class, $product);
            $selectedOrder[] = $this->ids->getKey($product->getId());
        }

        $slotContent = [];
        foreach ($slider->slots['product-card'] ?? [] as $element) {
            $slotContent[$element->id] = $element;
        }

        foreach ($selectedOrder as $index => $productKey) {
            $card = $slotContent[$cardId]->forItem($index)->properties['product'] ?? null;
            static::assertInstanceOf(SalesChannelProductEntity::class, $card);
            static::assertSame($this->ids->get((string) $productKey), $card->getId());
            static::assertSame($this->grossPrice((string) $productKey), $card->getCalculatedPrice()->getUnitPrice());
            static::assertSame($this->ids->get('cover-media-' . $productKey), $card->getCover()?->getMedia()?->getId());
            static::assertSame([], $card->getVariation());

            static::assertSame(
                \sprintf('<p>%s|%s|%s|%s|%s</p>', $this->productName((string) $productKey), $this->productNumber((string) $productKey), 'Description ' . $productKey, 'Meta ' . $productKey, 'keyword-' . $productKey),
                $slotContent[$textId]->forItem($index)->properties['text'] ?? null,
            );

            $cover = $slotContent[$imageId]->forItem($index)->properties['media'] ?? null;
            static::assertInstanceOf(MediaEntity::class, $cover);
            static::assertSame($this->ids->get('cover-media-' . $productKey), $cover->getId());

            $gallery = $slotContent[$galleryId]->forItem($index)->properties['mediaItems'] ?? null;
            static::assertInstanceOf(MediaCollection::class, $gallery);
            static::assertSame(
                [$this->ids->get('cover-media-product-0')],
                array_values($gallery->getIds()),
                'The slider does not load the media association, so product.media has no value and the authored media serves.',
            );
        }
    }

    #[TestDox('renders the variant summary of a manually selected variant with the group of each option')]
    public function testManuallySelectedVariantRendersItsVariantSummary(): void
    {
        $cardId = $this->insertCard($this->ids->get('grid'), 'content');

        $tree = json_decode((string) json_encode($this->layout()->getLayout()), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($tree);
        static::assertSame($cardId, $tree[0]['slots']['content'][0]['id'] ?? null);
        static::assertSame(
            ['entity' => 'product', 'property' => 'productId', 'associations' => ['options.group']],
            $tree[0]['slots']['content'][0]['dataRequirements']['product']['config'] ?? null,
        );
        $tree[0]['slots']['content'][0]['properties']['productId'] = $this->ids->get('variant');
        $this->repository('content_layout.repository')->update([[
            'id' => $this->ids->get('layout'),
            'layout' => $tree,
        ]], Context::createDefaultContext());

        $html = $this->render();
        $summaries = $this->query($html, '//*[@data-element-id="' . $cardId . '"]//*[contains(@class, "sw-product-variants__variant")]');
        static::assertCount(1, $summaries, $html);
        $summary = $summaries->item(0);
        static::assertInstanceOf(\DOMElement::class, $summary);
        static::assertStringContainsString('Color: Red', $summary->textContent);
    }

    /**
     * The layout write rejects a slider without products, so the slider is inserted into the draft tree first, as
     * the editor does, and saved together with its selection.
     */
    private function insertSliderWithSelectedProducts(): string
    {
        $insert = new InsertElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            'Sw:Product:Slider',
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $this->ids->get('grid'),
            slot: 'content',
        );
        $draft = $insert->apply(new StoredTree($this->layout()->getLayout(), 'category'));
        $sliderId = $insert->affected()[0];

        $tree = json_decode((string) json_encode($draft->roots), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($tree);
        static::assertSame($sliderId, $tree[0]['slots']['content'][0]['id'] ?? null);
        static::assertSame(
            ['entity' => 'product', 'property' => 'productIds'],
            $tree[0]['slots']['content'][0]['dataRequirements']['products']['config'] ?? null,
        );

        $tree[0]['slots']['content'][0]['properties']['productIds'] = array_map($this->ids->get(...), self::PRODUCT_KEYS);

        $this->repository('content_layout.repository')->update([[
            'id' => $this->ids->get('layout'),
            'layout' => $tree,
        ]], Context::createDefaultContext());

        return $sliderId;
    }

    /**
     * Inserts a second slider through the draft pipeline, as the editor does, so it brings its product card, and saves
     * it with the same selection as {@see insertSliderWithSelectedProducts()}.
     */
    private function insertSliderWithBroughtCard(): string
    {
        $result = static::getContainer()->get(MutationPipeline::class)->run(
            new InsertElement(
                static::getContainer()->get(ContentSystemElementTypeRegistry::class),
                'Sw:Product:Slider',
                static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
                static::getContainer()->get(BindingApplicator::class),
                parentElementId: $this->ids->get('grid'),
                slot: 'content',
            ),
            new StoredTree($this->layout()->getLayout(), 'category'),
            static::getContainer()->get(RootSourceRegistry::class)->resolveGated('category', Context::createDefaultContext()),
        );
        $sliderId = $result->affectedElementIds[0];
        $card = $result->layout->find($sliderId)?->slots['product-card'][0] ?? null;
        static::assertNotNull($card);
        static::assertSame('Sw:Product:Card', $card->component);
        static::assertSame('default', $card->property('layout')?->jsonSerialize());

        $tree = json_decode((string) json_encode($result->layout->roots), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($tree);
        foreach ($tree[0]['slots']['content'] as $index => $element) {
            if ($element['id'] === $sliderId) {
                $tree[0]['slots']['content'][$index]['properties']['productIds'] = array_map($this->ids->get(...), self::PRODUCT_KEYS);
            }
        }

        $this->repository('content_layout.repository')->update([[
            'id' => $this->ids->get('layout'),
            'layout' => $tree,
        ]], Context::createDefaultContext());

        return $sliderId;
    }

    /**
     * The card HTML of each slider item keyed by its product, without the markers `Slot.html.twig` adds to slot
     * content and with whitespace runs collapsed, because the slot renders the card at a different indentation.
     *
     * @return array<string, string>
     */
    private function cardsByProduct(string $html, string $sliderId): array
    {
        $items = $this->query($html, '//*[@data-element-id="' . $sliderId . '"]' . self::ITEM_XPATH);

        $cards = [];
        foreach ($items as $item) {
            static::assertInstanceOf(\DOMElement::class, $item);
            $card = $this->single($item, './*[contains(concat(" ", normalize-space(@class), " "), " sw-product-card ")]');
            $cardHtml = (string) preg_replace('/ data-element-(id|item)="[^"]*"/', '', (string) $card->ownerDocument?->saveHTML($card));
            $cards[$this->productKeyOf($item)] = (string) preg_replace('/\s+/', ' ', $cardHtml);
        }

        ksort($cards);

        return $cards;
    }

    private function insertCard(string $parentElementId, string $slot): string
    {
        $result = $this->mutate(new InsertElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            'Sw:Product:Card',
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $parentElementId,
            slot: $slot,
        ));

        $card = $result->layout->find($result->affectedElementIds[0]);
        static::assertNotNull($card);
        static::assertSame('Sw:Product:Card', $card->component);

        return $card->id;
    }

    private function assertItemScopedProductConsumer(string $elementId): void
    {
        $consumer = (new StoredTree($this->layout()->getLayout(), 'category'))->find($elementId)?->contextDefinitions->getAllConsumers()['product'] ?? null;
        static::assertNotNull($consumer);
        static::assertSame(ConsumerScope::Item, $consumer->scope);
        static::assertSame(['type' => 'root', 'id' => 'product'], $consumer->source?->jsonSerialize());
    }

    private function attachText(string $parentId, string $slot, string $text): string
    {
        $result = $this->mutate(new AttachElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            new StoredElement('text', 'Sw:Content:Text', properties: [
                'text' => StoredValue::ofMap([Defaults::LANGUAGE_SYSTEM => StoredValue::ofString($text)]),
            ]),
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $parentId,
            slot: $slot,
        ));

        return $result->affectedElementIds[0];
    }

    /**
     * The image enters with an authored media because a layout write rejects a required media nothing fills; the
     * editor instead saves only after the mapping is made.
     */
    private function attachMappedImage(string $sliderId, MappingSourceReference $source): string
    {
        $attached = $this->mutate(new AttachElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            new StoredElement('image', 'Sw:Media:Image', properties: [
                'mediaId' => StoredValue::ofString($this->ids->get('cover-media-product-0')),
            ]),
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $sliderId,
            slot: 'product-card',
        ));
        $imageId = $attached->affectedElementIds[0];

        $this->mutate(static::getContainer()->get(PropertyMappingMutationFactory::class)->map($imageId, 'media', $source, ConsumerScope::Item));

        return $imageId;
    }

    private function attachMappedGallery(string $sliderId): string
    {
        $attached = $this->mutate(new AttachElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            new StoredElement('gallery', 'Sw:Media:Gallery', properties: [
                'mediaIds' => StoredValue::ofList([StoredValue::ofString($this->ids->get('cover-media-product-0'))]),
            ]),
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $sliderId,
            slot: 'product-card',
        ));
        $galleryId = $attached->affectedElementIds[0];

        $this->mutate(static::getContainer()->get(PropertyMappingMutationFactory::class)->map(
            $galleryId,
            'mediaItems',
            MappingSourceReference::root('product', 'media'),
            ConsumerScope::Item,
        ));

        return $galleryId;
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

    private function layout(): ContentLayoutEntity
    {
        $layout = $this->repository('content_layout.repository')
            ->search(new Criteria([$this->ids->get('layout')]), Context::createDefaultContext())
            ->getEntities()
            ->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    private function render(): string
    {
        $response = $this->request('GET', 'content/category/' . $this->ids->get('category'), []);

        $html = (string) $response->getContent();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $html);

        return $html;
    }

    private function renderedSlider(): RenderedElement
    {
        $response = static::getContainer()->get(AbstractContentRoute::class)->load(
            'category/' . $this->ids->get('category'),
            new Request(),
            static::getContainer()->get(SalesChannelContextFactory::class)->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL),
        );
        static::assertInstanceOf(ContentRouteResponse::class, $response);

        $slider = $response->getRenderResult()->tree[0]->slots['content'][0] ?? null;
        static::assertInstanceOf(RenderedElement::class, $slider);
        static::assertSame('Sw:Product:Slider', $slider->component);

        return $slider;
    }

    /**
     * The slider loads no option groups, so not even the variant names an option, as before the slot existed.
     */
    private function assertNoVariantSummary(\DOMElement $item): void
    {
        static::assertCount(
            0,
            $this->query((string) $item->ownerDocument?->saveHTML($item), '//*[contains(@class, "sw-product-variants__variant")]'),
        );
    }

    /**
     * The product an item renders, told by the buy form every product card carries.
     */
    private function productKeyOf(\DOMElement $item): string
    {
        $html = (string) $item->ownerDocument?->saveHTML($item);
        $keys = array_values(array_filter(
            self::PRODUCT_KEYS,
            fn (string $key): bool => str_contains($html, 'lineItems[' . $this->ids->get($key) . '][id]'),
        ));
        static::assertCount(1, $keys, $html);

        return $keys[0];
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
        $this->persistContentLayout($this->ids->create('layout'), 'product-card-render', '1.0.0', 'category', [[
            'id' => $this->ids->create('grid'),
            'component' => 'Sw:Grid:Container',
        ]]);

        $this->assignLayoutToCategory(
            $this->ids->create('assignment'),
            $this->ids->get('category'),
            $this->ids->get('layout'),
        );
    }

    /**
     * The variant inherits the price of its parent.
     */
    private function grossPrice(string $key): float
    {
        return $key === 'variant' ? 15.0 : 20.0 + (float) array_search($key, self::PRODUCT_KEYS, true);
    }

    private function productName(string $key): string
    {
        return 'Product card render ' . $key;
    }

    private function productNumber(string $key): string
    {
        return 'SW-SLIDER-' . $key;
    }

    /**
     * Two simple products and a variant whose parent carries the shared data; every product has its own cover.
     */
    private function createProducts(): void
    {
        $salesChannelIds = static::getContainer()->get(Connection::class)
            ->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM sales_channel');
        $visibilities = array_map(
            static fn (string $salesChannelId): array => [
                'salesChannelId' => $salesChannelId,
                'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
            ],
            $salesChannelIds,
        );

        $products = [[
            'id' => $this->ids->create('parent'),
            'productNumber' => 'SW-SLIDER-parent',
            'name' => 'Product card render parent',
            'active' => true,
            'stock' => 10,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $this->grossPrice('variant'), 'net' => 10, 'linked' => false]],
            'tax' => ['id' => $this->ids->create('tax'), 'name' => 'product-card-render', 'taxRate' => 19],
            'visibilities' => $visibilities,
        ]];

        foreach (self::PRODUCT_KEYS as $key) {
            $product = [
                'id' => $this->ids->create($key),
                'productNumber' => $this->productNumber($key),
                'name' => $this->productName($key),
                'description' => 'Description ' . $key,
                'metaTitle' => 'Meta ' . $key,
                'keywords' => 'keyword-' . $key,
                'stock' => 10,
                'media' => [[
                    'id' => $this->ids->create('cover-' . $key),
                    'position' => 0,
                    'media' => [
                        'id' => $this->ids->create('cover-media-' . $key),
                        'fileName' => 'product-card-render-cover-' . $key,
                        'fileExtension' => 'png',
                        'mimeType' => 'image/png',
                        'path' => 'media/product-card-render-cover-' . $key . '.png',
                        'private' => false,
                    ],
                ]],
                'coverId' => $this->ids->get('cover-' . $key),
            ];

            if ($key === 'variant') {
                $product['parentId'] = $this->ids->get('parent');
                $product['options'] = [[
                    'id' => $this->ids->create('option'),
                    'name' => 'Red',
                    'group' => ['id' => $this->ids->create('group'), 'name' => 'Color'],
                ]];
            } else {
                $product += [
                    'active' => true,
                    'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $this->grossPrice($key), 'net' => 10, 'linked' => false]],
                    'tax' => ['id' => $this->ids->create('tax-' . $key), 'name' => 'product-card-render', 'taxRate' => 19],
                    'visibilities' => $visibilities,
                ];
            }

            $products[] = $product;
        }

        $this->repository('product.repository')->create($products, Context::createDefaultContext());
    }
}
