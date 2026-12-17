<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Content\Product\SalesChannel\HiddenCloseoutVariantLoader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(HiddenCloseoutVariantLoader::class)]
class HiddenCloseoutVariantLoaderTest extends TestCase
{
    public function testLoadsTheStoredHiddenVariantIdsPerProduct(): void
    {
        $hidden = (new HiddenCloseoutVariantLoader())->load(
            [
                'product1' => new CheapestPriceContainer(['hidden_closeout_variant_ids' => ['variant1' => true]]),
                'product2' => new CheapestPriceContainer([]),
            ],
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(['product1' => ['variant1' => true], 'product2' => []], $hidden);
    }

    public function testGetDecoratedThrowsDecorationPatternException(): void
    {
        static::expectException(DecorationPatternException::class);
        (new HiddenCloseoutVariantLoader())->getDecorated();
    }
}
