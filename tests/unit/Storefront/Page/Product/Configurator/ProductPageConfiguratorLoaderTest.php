<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Page\Product\Configurator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorLoader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Page\Product\Configurator\ProductPageConfiguratorLoader;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductPageConfiguratorLoader::class)]
class ProductPageConfiguratorLoaderTest extends TestCase
{
    public function testResetResetsTheDecoratedLoader(): void
    {
        $decorated = $this->createMock(ProductConfiguratorLoader::class);
        $decorated->expects($this->once())->method('reset');

        (new ProductPageConfiguratorLoader($decorated))->reset();
    }
}
