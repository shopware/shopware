<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\Cms;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\CmsSlotsDataResolver;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductBoxStruct;
use Shopware\Core\Content\Cms\SalesChannel\Struct\ProductSliderStruct;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\TaxAddToSalesChannelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
class HiddenCloseoutParentProductTest extends TestCase
{
    use IntegrationTestBehaviour;
    use TaxAddToSalesChannelTestBehaviour;

    private IdsCollection $ids;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
    }

    #[DataProvider('parentProvider')]
    public function testSliderAndBoxShowParentOnlyWithAvailableVariant(
        bool $hideCloseout,
        int $parentStock,
        int $variantStock,
        bool $variantActive,
        bool $expectedVisible
    ): void {
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.hideCloseoutProductsWhenOutOfStock', $hideCloseout);

        $this->createProduct($parentStock, $variantStock, $variantActive);
        $parentId = $this->ids->get('parent');

        $slots = $this->resolveSlots($parentId);

        $slider = $slots->get($this->ids->get('slider'))?->getData();
        static::assertInstanceOf(ProductSliderStruct::class, $slider);
        static::assertSame($expectedVisible, $slider->getProducts()?->has($parentId));

        $box = $slots->get($this->ids->get('box'))?->getData();
        static::assertInstanceOf(ProductBoxStruct::class, $box);
        static::assertSame($expectedVisible ? $parentId : null, $box->getProduct()?->getId());
    }

    /**
     * @return iterable<string, array{hideCloseout: bool, parentStock: int, variantStock: int, variantActive: bool, expectedVisible: bool}>
     */
    public static function parentProvider(): iterable
    {
        yield 'parent with own stock is hidden when all variants are sold out' => [
            'hideCloseout' => true,
            'parentStock' => 10,
            'variantStock' => 0,
            'variantActive' => true,
            'expectedVisible' => false,
        ];

        yield 'parent without own stock is hidden when all variants are sold out' => [
            'hideCloseout' => true,
            'parentStock' => 0,
            'variantStock' => 0,
            'variantActive' => true,
            'expectedVisible' => false,
        ];

        yield 'parent without own stock stays visible when a variant is in stock' => [
            'hideCloseout' => true,
            'parentStock' => 0,
            'variantStock' => 5,
            'variantActive' => true,
            'expectedVisible' => true,
        ];

        yield 'parent is hidden when the only variant in stock is inactive' => [
            'hideCloseout' => true,
            'parentStock' => 10,
            'variantStock' => 5,
            'variantActive' => false,
            'expectedVisible' => false,
        ];

        yield 'parent with sold out variants stays visible when the setting is disabled' => [
            'hideCloseout' => false,
            'parentStock' => 10,
            'variantStock' => 0,
            'variantActive' => true,
            'expectedVisible' => true,
        ];
    }

    private function createProduct(int $parentStock, int $variantStock, bool $variantActive): void
    {
        $product = (new ProductBuilder($this->ids, 'parent'))
            ->price(100)
            ->visibility()
            ->stock($parentStock)
            ->closeout()
            ->variant((new ProductBuilder($this->ids, 'sold-out-variant'))->stock(0)->closeout(null)->build())
            ->variant((new ProductBuilder($this->ids, 'variant'))->stock($variantStock)->closeout(null)->active($variantActive)->build())
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $this->addTaxDataToSalesChannel($this->context, $product['tax']);
    }

    private function resolveSlots(string $productId): CmsSlotCollection
    {
        $slots = new CmsSlotCollection([
            $this->createSlot('slider', 'product-slider', new FieldConfig('products', FieldConfig::SOURCE_STATIC, [$productId])),
            $this->createSlot('box', 'product-box', new FieldConfig('product', FieldConfig::SOURCE_STATIC, $productId)),
        ]);

        return static::getContainer()->get(CmsSlotsDataResolver::class)
            ->resolve($slots, new ResolverContext($this->context, new Request()));
    }

    private function createSlot(string $key, string $type, FieldConfig $config): CmsSlotEntity
    {
        $slot = new CmsSlotEntity();
        $slot->setId($this->ids->get($key));
        $slot->setType($type);
        $slot->setSlot($key);
        $slot->setBlockId(Uuid::randomHex());
        $slot->setFieldConfig(new FieldConfigCollection([$config]));

        return $slot;
    }
}
