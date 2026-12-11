<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CalculatedCheapestPrice;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElement;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\TestDefaults;
use Twig\Environment;

/**
 * @internal
 */
#[Package('discovery')]
class ProductCardComponentTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const TEMPLATE = __DIR__ . '/../../../../../src/Storefront/Resources/views/components/Sw/Product/Card.html.twig';

    /**
     * A declared slot the template does not render offers Studio a drop target that silently swallows whatever is
     * placed into it, and a rendered slot the type does not declare cannot be filled from a layout.
     */
    public function testDeclaresExactlyTheSlotsTheTemplateRenders(): void
    {
        preg_match_all('/<twig:Slot\s+name="([^"]+)"/', (string) file_get_contents(self::TEMPLATE), $matches);

        static::assertSame($matches[1], $this->declaredSlotNames());

        foreach ($this->type()->slots() as $slot) {
            static::assertNull($slot->repeat(), $slot->name());
        }
    }

    /**
     * Only the type's `defaultMapping` makes a card in the listing's repeated `product-card` slot show the product of
     * its own listing item without configuration.
     */
    public function testTakesItsProductFromTheCurrentItemOrThePageByDefault(): void
    {
        $product = $this->type()->properties()['product'] ?? null;
        static::assertNotNull($product);

        $schema = $product->toSchema();
        static::assertSame(SalesChannelProductEntity::class, $schema['type']);
        static::assertTrue($schema['mappable']);
        static::assertFalse($schema['required']);
        static::assertSame(['type' => 'root', 'id' => 'product'], $schema['defaultMapping']);
    }

    /**
     * The rating slot also needs the listing review setting and an average rating, so the product carries one.
     */
    public function testRendersTheContentOfEveryDeclaredSlot(): void
    {
        $html = $this->render(['product' => $this->product(), 'slots' => $this->slotMarkers()]);

        foreach ($this->declaredSlotNames() as $slot) {
            static::assertSame(1, substr_count($html, 'data-element-id="marker-' . $slot . '"'), $slot);
            static::assertStringContainsString('Slot ' . $slot, $html);
        }
    }

    public function testRendersAPlaceholderAndNoSlotWithoutAProduct(): void
    {
        $html = $this->render(['slots' => $this->slotMarkers()]);

        static::assertStringContainsString('sw-product-card', $html);
        static::assertStringNotContainsString('data-element-id="marker-', $html);
    }

    /**
     * Callers outside stored layouts omit declared properties: the product slider passes none of them and the
     * listing's default card passes only `layout`. Each prop fallback must therefore render what the declared default
     * renders. The price slot keeps its default content, the only place `showTaxInfo` takes effect. The declared
     * layout `listing` renders like the fallback `default`, because the render request carries no `listingLayout`.
     */
    public function testPropFallbacksRepeatTheDeclaredDefaults(): void
    {
        $declaredDefaults = $this->declaredDefaults();
        static::assertSame(['layout' => 'listing', 'showTaxInfo' => false, 'border' => false, 'rounded' => false], $declaredDefaults);

        $slots = $this->slotMarkers();
        unset($slots['price']);
        $props = ['product' => $this->product(), 'slots' => $slots];

        $withFallbacks = $this->render($props);
        static::assertSame($withFallbacks, $this->render([...$props, ...$declaredDefaults]));

        static::assertStringNotContainsString('tax-info-modal-', $withFallbacks);
        static::assertStringContainsString('tax-info-modal-', $this->render([...$props, 'showTaxInfo' => true]));
    }

    /**
     * @return array<string, string|int|float|bool>
     */
    private function declaredDefaults(): array
    {
        $declaredDefaults = [];
        foreach ($this->type()->properties() as $name => $property) {
            $default = $property->toSchema()['default'];
            if ($default !== null) {
                $declaredDefaults[$name] = $default;
            }
        }

        return $declaredDefaults;
    }

    private function type(): ContentSystemElementTypeSpecification
    {
        $types = static::getContainer()->get(ContentSystemElementTypeRegistry::class);
        static::assertInstanceOf(AbstractContentSystemElementTypeRegistry::class, $types);

        return $types->get('Sw:Product:Card');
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
     * @return array<string, list<RenderedElement>>
     */
    private function slotMarkers(): array
    {
        $slots = [];
        foreach ($this->declaredSlotNames() as $slot) {
            $slots[$slot] = [new RenderedElement('marker-' . $slot, 'Sw:Content:Text', ['text' => '<p>Slot ' . $slot . '</p>'])];
        }

        return $slots;
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(array $props): string
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        return StorefrontTwigRenderer::render(
            static::getContainer(),
            $twig->createTemplate('{{ component(\'Sw:Product:Card\', props) }}'),
            ['props' => $props],
            $context,
        );
    }

    private function product(): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId(Uuid::randomHex());
        $product->setTranslated(['name' => 'Card product']);
        $product->setRatingAverage(4.0);

        $price = new CalculatedPrice(19.99, 19.99, new CalculatedTaxCollection(), new TaxRuleCollection());
        $product->setCalculatedPrice($price);
        $product->setCalculatedPrices(new PriceCollection());
        $product->setCalculatedCheapestPrice(CalculatedCheapestPrice::createFrom($price));

        return $product;
    }
}
