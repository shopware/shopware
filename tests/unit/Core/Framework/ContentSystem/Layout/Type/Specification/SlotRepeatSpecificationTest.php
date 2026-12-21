<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotRepeatSpecification::class)]
class SlotRepeatSpecificationTest extends TestCase
{
    public function testExposesTheCollectionPropertyAndTheItemName(): void
    {
        $repeat = new SlotRepeatSpecification('listing', 'product');

        static::assertSame('listing', $repeat->over());
        static::assertSame('product', $repeat->as());
        static::assertSame(['over' => 'listing', 'as' => 'product'], $repeat->toSchema());
    }
}
