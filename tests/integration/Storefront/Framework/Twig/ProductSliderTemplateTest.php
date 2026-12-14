<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('discovery')]
class ProductSliderTemplateTest extends TestCase
{
    use IntegrationTestBehaviour;

    #[DataProvider('minWidthProvider')]
    public function testItemMinWidthIsRenderedInPixels(string $minWidth, string $expectedStyle): void
    {
        $output = $this->renderSlider($minWidth);

        static::assertStringContainsString($expectedStyle, $output);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function minWidthProvider(): iterable
    {
        yield 'with unit' => ['300px', 'style="--product-slider-item-min-width: 300px"'];
        yield 'without unit' => ['300', 'style="--product-slider-item-min-width: 300px"'];
    }

    private function renderSlider(string $minWidth): string
    {
        $ids = new IdsCollection();

        (new ProductBuilder($ids, 'slider-product'))
            ->price(10.0)
            ->visibility()
            ->write(static::getContainer());

        $context = static::getContainer()->get(SalesChannelContextFactory::class)->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        $product = static::getContainer()->get('sales_channel.product.repository')
            ->search(new Criteria([$ids->get('slider-product')]), $context)
            ->getEntities()
            ->first();
        static::assertInstanceOf(SalesChannelProductEntity::class, $product);

        return StorefrontTwigRenderer::render(static::getContainer(), '@Storefront/storefront/element/cms-element-product-slider.html.twig', [
            'context' => $context,
            'element' => [
                'type' => 'product-slider',
                'data' => ['products' => ['elements' => [$product]]],
            ],
            'sliderConfig' => [
                'elMinWidth' => ['value' => $minWidth],
                'displayMode' => ['value' => 'standard'],
                'boxLayout' => ['value' => 'standard'],
                'navigationArrows' => ['value' => 'outside'],
            ],
        ], $context);
    }
}
