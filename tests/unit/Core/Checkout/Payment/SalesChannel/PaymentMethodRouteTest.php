<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Payment\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\Extension\PaymentMethodRouteExtension;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\RuleIdMatcher;
use Shopware\Core\Framework\Script\Execution\ScriptExecutor;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\Test\Generator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PaymentMethodRoute::class)]
class PaymentMethodRouteTest extends TestCase
{
    public function testPublishesExtension(): void
    {
        $request = new Request();
        $context = Generator::generateSalesChannelContext();
        $criteria = new Criteria();
        $response = static::createStub(PaymentMethodRouteResponse::class);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('payment-method-route.load.pre', static function (PaymentMethodRouteExtension $extension) use ($request, $context, $criteria, $response): void {
            static::assertSame(['request' => $request, 'context' => $context, 'criteria' => $criteria], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new PaymentMethodRoute(
            static::createStub(SalesChannelRepository::class),
            static::createStub(CacheTagCollector::class),
            static::createStub(ScriptExecutor::class),
            static::createStub(RuleIdMatcher::class),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->load($request, $context, $criteria));
    }

    public function testSortsByPositionThenNameForDeterministicOrder(): void
    {
        $context = Generator::generateSalesChannelContext();

        $repo = $this->createMock(SalesChannelRepository::class);
        $repo
            ->expects($this->once())
            ->method('search')
            ->with(static::callback(static function (Criteria $criteria): bool {
                static::assertEquals([
                    new FieldSorting('position'),
                    new FieldSorting('name', FieldSorting::ASCENDING),
                ], $criteria->getSorting());

                return true;
            }))
            ->willReturn(new EntitySearchResult(
                'payment_method',
                0,
                new PaymentMethodCollection(),
                null,
                new Criteria(),
                $context->getContext()
            ));

        $route = new PaymentMethodRoute(
            $repo,
            static::createStub(CacheTagCollector::class),
            static::createStub(ScriptExecutor::class),
            static::createStub(RuleIdMatcher::class),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $route->load(new Request(), $context, new Criteria());
    }
}
