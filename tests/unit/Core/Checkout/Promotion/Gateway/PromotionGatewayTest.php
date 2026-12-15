<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Promotion\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Promotion\Gateway\PromotionGateway;
use Shopware\Core\Checkout\Promotion\PromotionCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PromotionGateway::class)]
class PromotionGatewayTest extends TestCase
{
    public function testPromotionsWithEqualPriorityAreSortedDeterministically(): void
    {
        $repository = new StaticEntityRepository([
            static function (Criteria $criteria): PromotionCollection {
                static::assertSame('cart::promotion', $criteria->getTitle());
                static::assertEquals(
                    [
                        new FieldSorting('priority', FieldSorting::DESCENDING),
                        new FieldSorting('id', FieldSorting::ASCENDING),
                    ],
                    $criteria->getSorting()
                );

                return new PromotionCollection();
            },
        ]);

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        $gateway = new PromotionGateway($repository);
        $gateway->get(new Criteria(), $context);
    }
}
