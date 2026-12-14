<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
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
}
