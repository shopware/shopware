<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CalculatedCheapestPrice;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElement;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\TestDefaults;
use Twig\Environment;

/**
 * @internal
 */
#[Package('discovery')]
class ProductSliderComponentTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const TEMPLATE = __DIR__ . '/../../../../../src/Storefront/Resources/views/components/Sw/Product/Slider.html.twig';

    private const ITEM_XPATH = '//*[contains(concat(" ", normalize-space(@class), " "), " sw-product-slider__list ")]'
        . '/*[contains(concat(" ", normalize-space(@class), " "), " sw-product-slider__item ")]';

    /**
     * A declared slot the template does not render offers Studio a drop target that silently swallows whatever is
     * placed into it, and a rendered slot the type does not declare cannot be filled from a layout.
     */
    public function testDeclaresExactlyTheSlotsTheTemplateRenders(): void
    {
        preg_match_all('/<twig:Slot\s+name="([^"]+)"/', (string) file_get_contents(self::TEMPLATE), $matches);

        static::assertSame($matches[1], $this->declaredSlotNames());
        static::assertSame(['product-card'], $this->declaredSlotNames());
    }

    /**
     * The server takes the items from the slider's own loaded `products`, so the template must loop over that very
     * property; the products are the item source `product`, whose catalogue a Product Card in the slot is seeded from.
     */
    public function testRepeatsTheProductCardSlotOverItsProducts(): void
    {
        $repeat = $this->type()->slots()[0]->repeat();
        static::assertNotNull($repeat);
        static::assertSame(['over' => 'products', 'as' => 'product'], ['over' => $repeat->over(), 'as' => $repeat->as()]);

        $products = $this->type()->properties()['products'] ?? null;
        static::assertNotNull($products);
        static::assertSame(SalesChannelProductCollection::class, $products->toSchema()['type']);
    }

    /**
     * Every product of the collection is one slider item, in the collection's iteration order and without filtering,
     * because item `i` of the server's item sequence is the `i`-th entry of that same iteration. The products are
     * added out of id order to tell iteration order from any sorting.
     */
    public function testAnEmptySlotRendersTheDefaultCardOfEachProductInIterationOrder(): void
    {
        $products = $this->products(['c', 'a', 'b']);

        $withEmptySlot = $this->render(['products' => $products, 'slots' => ['product-card' => []]]);
        static::assertSame(
            $this->normalizeWhitespace($this->render(['products' => $products])),
            $this->normalizeWhitespace($withEmptySlot),
        );

        $items = $this->sliderItems($withEmptySlot);
        static::assertCount(3, $items);

        foreach (array_values($products->getElements()) as $index => $product) {
            $children = $this->elementChildren($items[$index]);
            static::assertCount(1, $children);
            static::assertContains('sw-product-card', $this->classTokens($children[0]));
            static::assertFalse($children[0]->hasAttribute('data-element-item'));
            static::assertSame(
                $product->getTranslation('name'),
                trim($this->single($children[0], './/*[contains(@class, "sw-product-card__title-link")]')->textContent),
            );
        }
    }

    /**
     * A product box built from several elements must not split one product over several scroll-snap items.
     */
    public function testAFilledSlotRendersOneSliderItemPerProductWithItsItemIndex(): void
    {
        $html = $this->render([
            'products' => $this->products(['a', 'b', 'c']),
            'slots' => [
                'product-card' => [
                    new RenderedElement('box-image', 'Sw:Content:Text', ['text' => '<p>Image</p>']),
                    new RenderedElement('box-price', 'Sw:Content:Text', ['text' => '<p>Price</p>']),
                ],
            ],
        ]);

        $items = $this->sliderItems($html);
        static::assertCount(3, $items);
        static::assertStringNotContainsString('sw-product-card', $html);

        foreach ($items as $index => $item) {
            static::assertSame(['sw-product-slider__item'], $this->classTokens($item));
            static::assertSame(
                [['box-image', (string) $index], ['box-price', (string) $index]],
                array_map(
                    static fn (\DOMElement $child): array => [$child->getAttribute('data-element-id'), $child->getAttribute('data-element-item')],
                    $this->elementChildren($item),
                ),
            );
        }
    }

    public function testRendersTheItemValuesOfEachProductInItsOwnSliderItem(): void
    {
        $html = $this->render([
            'products' => $this->products(['a', 'b']),
            'slots' => [
                'product-card' => [
                    new RenderedElement('box-name', 'Sw:Content:Text', itemProperties: [['text' => '<p>Name 0</p>'], ['text' => '<p>Name 1</p>']]),
                ],
            ],
        ]);

        $items = $this->sliderItems($html);
        static::assertCount(2, $items);

        foreach ($items as $index => $item) {
            static::assertSame('Name ' . $index, trim($item->textContent));
        }
    }

    public function testAnEmptyProductCollectionRendersThePlaceholdersAndNoSlotContent(): void
    {
        $html = $this->render([
            'products' => new SalesChannelProductCollection(),
            'slots' => ['product-card' => [new RenderedElement('box', 'Sw:Content:Text', ['text' => '<p>Box</p>'])]],
        ]);

        static::assertStringContainsString('aria-hidden', $html);
        static::assertStringNotContainsString('data-element-id="box"', $html);
    }

    private function type(): ContentSystemElementTypeSpecification
    {
        $types = static::getContainer()->get(ContentSystemElementTypeRegistry::class);
        static::assertInstanceOf(AbstractContentSystemElementTypeRegistry::class, $types);

        return $types->get('Sw:Product:Slider');
    }

    /**
     * @return list<string>
     */
    private function declaredSlotNames(): array
    {
        return array_map(
            static fn (SlotSpecification $slot): string => $slot->name(),
            $this->type()->slots(),
        );
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(array $props): string
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create('slider-component-test', TestDefaults::SALES_CHANNEL);

        return StorefrontTwigRenderer::render(
            static::getContainer(),
            $twig->createTemplate('{{ component(\'Sw:Product:Slider\', props) }}'),
            ['props' => $props],
            $context,
        );
    }

    private function normalizeWhitespace(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/>\s+</', '><', $html)));
    }

    /**
     * @return list<\DOMElement>
     */
    private function sliderItems(string $html): array
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?><!DOCTYPE html><html><body>' . $html . '</body></html>');
        libxml_clear_errors();

        $nodes = (new \DOMXPath($document))->query(self::ITEM_XPATH);
        static::assertInstanceOf(\DOMNodeList::class, $nodes);

        $items = [];
        foreach ($nodes as $node) {
            static::assertInstanceOf(\DOMElement::class, $node);
            $items[] = $node;
        }

        return $items;
    }

    /**
     * @return list<\DOMElement>
     */
    private function elementChildren(\DOMElement $element): array
    {
        $children = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $children[] = $child;
            }
        }

        return $children;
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

    /**
     * @return list<string>
     */
    private function classTokens(\DOMElement $element): array
    {
        return array_values(array_filter(explode(' ', $element->getAttribute('class'))));
    }

    /**
     * @param list<string> $idDigits one hex digit per product, repeated into its id
     */
    private function products(array $idDigits): SalesChannelProductCollection
    {
        $products = new SalesChannelProductCollection();
        foreach ($idDigits as $digit) {
            $product = new SalesChannelProductEntity();
            $product->setId(str_repeat($digit, 32));
            $product->setTranslated(['name' => 'Slider product ' . $digit]);
            $product->setAvailable(true);
            $product->setChildCount(0);
            $product->setCalculatedMaxPurchase(10);
            $product->setStock(10);
            $product->setMinPurchase(1);
            $product->setIsCloseout(false);

            $price = new CalculatedPrice(19.99, 19.99, new CalculatedTaxCollection(), new TaxRuleCollection());
            $product->setCalculatedPrice($price);
            $product->setCalculatedPrices(new PriceCollection());
            $product->setCalculatedCheapestPrice(CalculatedCheapestPrice::createFrom($price));

            $products->add($product);
        }

        return $products;
    }
}
