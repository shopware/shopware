<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Storefront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mutation\LayoutMutation;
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
 * Pins the authoring-to-render flow of an explicit item mapping: an image attached to the listing's
 * `product-card` slot of a category layout and mapped to the cover of the current item through the persisted
 * map-property mutation shows, on each rendered card, the cover of that card's product. A buy button beside it,
 * seeded with the current item, names the product of each card.
 *
 * A sibling of {@see ListingLayoutItemMappingRenderTest} for the same reason that class is a sibling of
 * {@see ListingLayoutDefaultPresentationRenderTest}: `TwigAppVariable::getRequest()` memoizes the first
 * `app.request` per container, so the class boots a fresh kernel before its one render.
 *
 * @internal
 */
#[Package('framework')]
class ListingLayoutItemImageMappingRenderTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const PRODUCT_COUNT = 2;

    private const FALLBACK_FILE_NAME = 'listing-item-fallback-media';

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
        $this->repository('media.repository')->create([[
            'id' => $this->ids->create('fallback-media'),
            'fileName' => self::FALLBACK_FILE_NAME,
            'fileExtension' => 'png',
            'mimeType' => 'image/png',
            'path' => 'media/' . self::FALLBACK_FILE_NAME . '.png',
            'private' => false,
        ]], Context::createDefaultContext());
        $this->createCategoryWithProducts();
        $this->persistLayout();
    }

    #[TestDox('maps an image in the product-card slot to the cover of the current item and renders each card with its own cover')]
    public function testImageMappedToTheItemCoverRendersTheCoverOfEachCard(): void
    {
        $this->insertBuyButton();
        $imageId = $this->attachImageWithFallbackMedia();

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

        $html = $this->render();
        $cards = $this->query($html, self::CARD_XPATH);
        static::assertCount(self::PRODUCT_COUNT, $cards, $html);

        $renderedCovers = [];
        foreach ($cards as $card) {
            static::assertInstanceOf(\DOMElement::class, $card);
            $cardHtml = (string) $card->ownerDocument?->saveHTML($card);

            static::assertStringNotContainsString(self::FALLBACK_FILE_NAME, $cardHtml);
            $covers = array_values(array_filter(
                $this->coverFileNames(),
                static fn (string $fileName): bool => str_contains($cardHtml, $fileName),
            ));
            static::assertCount(1, $covers, $cardHtml);

            $productIds = array_values(array_filter(
                $this->productIds(),
                static fn (string $id): bool => str_contains($cardHtml, 'lineItems[' . $id . '][id]'),
            ));
            static::assertCount(1, $productIds, $cardHtml);
            static::assertSame($this->coverFileName($productIds[0]), $covers[0], $cardHtml);
            $renderedCovers[] = $covers[0];
        }

        static::assertEqualsCanonicalizing($this->coverFileNames(), $renderedCovers);
    }

    private function insertBuyButton(): void
    {
        $this->mutate(new InsertElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            'Sw:Product:BuyButton',
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $this->ids->get('grid'),
            slot: 'content',
        ));
    }

    /**
     * The image enters with an authored media because a layout write rejects a required media nothing fills; the
     * editor instead saves only after the mapping is made.
     */
    private function attachImageWithFallbackMedia(): string
    {
        $attached = $this->mutate(new AttachElement(
            static::getContainer()->get(ContentSystemElementTypeRegistry::class),
            new StoredElement('image', 'Sw:Media:Image', properties: [
                'mediaId' => StoredValue::ofString($this->ids->get('fallback-media')),
            ]),
            static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
            static::getContainer()->get(BindingApplicator::class),
            parentElementId: $this->ids->get('grid'),
            slot: 'content',
        ));

        return $attached->affectedElementIds[0];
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

    private function persistLayout(): void
    {
        $this->persistContentLayout($this->ids->create('layout'), 'listing-layout-item-image-mapping', '1.0.0', 'category', [[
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
            'name' => 'Listing layout item image mapping category',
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

    private function coverFileName(string $productId): string
    {
        return 'listing-item-cover-' . $productId;
    }

    /**
     * @return list<string>
     */
    private function coverFileNames(): array
    {
        return array_map($this->coverFileName(...), $this->productIds());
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
            $coverId = $this->ids->create('cover-' . $index);

            $products[] = [
                'id' => $id,
                'productNumber' => $id,
                'name' => 'Listing layout item image mapping product ' . $index,
                'active' => true,
                'stock' => 10,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15 + $index, 'net' => 10, 'linked' => false]],
                'tax' => ['id' => $this->ids->create('tax-' . $index), 'name' => 'listing-layout-item-image-mapping', 'taxRate' => 19],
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
