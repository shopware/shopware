<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SalesChannel\Detail;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorLoader;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('inventory')]
class ProductConfiguratorLoaderResetTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    public function testServicesResetterForgetsTheLoadedConfigurators(): void
    {
        $ids = new IdsCollection();

        $product = (new ProductBuilder($ids, 'shirt'))
            ->price(10)
            ->visibility()
            ->configuratorSetting('red', 'color')
            ->configuratorSetting('blue', 'color')
            ->variant((new ProductBuilder($ids, 'red-shirt'))->option('red', 'color')->build())
            ->variant((new ProductBuilder($ids, 'blue-shirt'))->option('blue', 'color')->build())
            ->build();

        $productRepository = static::getContainer()->get('product.repository');
        $productRepository->create([$product], Context::createDefaultContext());

        $context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        $redShirt = static::getContainer()->get('sales_channel.product.repository')
            ->search(new Criteria([$ids->get('red-shirt')]), $context)
            ->getEntities()
            ->first();
        static::assertInstanceOf(SalesChannelProductEntity::class, $redShirt);

        $loader = static::getContainer()->get(ProductConfiguratorLoader::class);

        static::assertEqualsCanonicalizing(array_values($ids->getList(['red', 'blue'])), $this->getOptionIds($loader->load($redShirt, $context)));

        $productRepository->delete([['id' => $ids->get('blue-shirt')]], Context::createDefaultContext());

        static::assertEqualsCanonicalizing(array_values($ids->getList(['red', 'blue'])), $this->getOptionIds($loader->load($redShirt, $context)));

        static::getContainer()->get('services_resetter')->reset();

        static::assertSame([$ids->get('red')], $this->getOptionIds($loader->load($redShirt, $context)));
    }

    /**
     * @return list<string>
     */
    private function getOptionIds(PropertyGroupCollection $groups): array
    {
        $optionIds = [];
        foreach ($groups as $group) {
            foreach ($group->getOptions() ?? [] as $option) {
                $optionIds[] = $option->getId();
            }
        }

        return $optionIds;
    }
}
