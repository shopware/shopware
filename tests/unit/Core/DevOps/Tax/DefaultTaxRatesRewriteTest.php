<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesRewrite;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(DefaultTaxRatesRewrite::class)]
class DefaultTaxRatesRewriteTest extends TestCase
{
    public function testCarriesDatasetAndChanges(): void
    {
        $rewrite = new DefaultTaxRatesRewrite(['DE' => ['standard_rate' => 20]], ['DE: standard rate 19 -> 20']);

        static::assertSame(['DE' => ['standard_rate' => 20]], $rewrite->dataset);
        static::assertSame(['DE: standard rate 19 -> 20'], $rewrite->changes);
    }
}
