<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Event\AddressListingCriteriaEvent;
use Shopware\Core\Checkout\Customer\Extension\ListAddressRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\ListAddressRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\ListAddressRouteResponse;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ListAddressRoute::class)]
class ListAddressRouteTest extends TestCase
{
    /**
     * @var Stub&SalesChannelRepository<CustomerAddressCollection>
     */
    private Stub&SalesChannelRepository $addressRepository;

    private CollectingEventDispatcher $eventDispatcher;

    private ListAddressRoute $route;

    protected function setUp(): void
    {
        $this->addressRepository = static::createStub(SalesChannelRepository::class);
        $this->eventDispatcher = new CollectingEventDispatcher();

        $this->route = new ListAddressRoute(
            $this->addressRepository,
            $this->eventDispatcher,
            new ExtensionDispatcher(new EventDispatcher())
        );
    }

    public function testGetDecoratedThrowsException(): void
    {
        $this->expectException(DecorationPatternException::class);
        $this->route->getDecorated();
    }

    public function testLoad(): void
    {
        $criteria = new Criteria();
        $context = Generator::generateSalesChannelContext();
        $customer = $context->getCustomer();
        static::assertNotNull($customer);

        $searchResult = static::createStub(EntitySearchResult::class);
        $searchResult->method('getEntities')->willReturn(
            new CustomerAddressCollection([$context->getShippingLocation()->getAddress() ?? new CustomerAddressEntity()])
        );

        /** @var MockObject&SalesChannelRepository<CustomerAddressCollection> $addressRepository */
        $addressRepository = $this->createMock(SalesChannelRepository::class);
        $addressRepository->expects($this->once())
            ->method('search')
            ->with(
                static::callback(static function (Criteria $criteria) {
                    return $criteria->hasAssociation('salutation')
                        && $criteria->hasAssociation('country')
                        && $criteria->hasAssociation('countryState');
                }),
                $context
            )
            ->willReturn($searchResult);

        $route = new ListAddressRoute($addressRepository, $this->eventDispatcher, new ExtensionDispatcher(new EventDispatcher()));

        $response = $route->load($criteria, $context, $customer);

        static::assertCount(1, $response->getAddressCollection());

        $events = $this->eventDispatcher->getEvents();
        static::assertInstanceOf(AddressListingCriteriaEvent::class, $events[0]);
        static::assertSame($criteria, $events[0]->getCriteria());
        static::assertSame($context, $events[0]->getSalesChannelContext());
    }

    #[DataProvider('totalCountModeProvider')]
    public function testLoadCountsAllAddressesWhenTheLimitWasNotRequested(bool $limitNotRequested, int $requestedMode, int $expectedMode): void
    {
        $criteria = $this->loadWithTotalCountMode($limitNotRequested, $requestedMode);

        static::assertSame($expectedMode, $criteria->getTotalCountMode());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLoadKeepsTheTotalCountModeBeforeTheMajor(): void
    {
        $criteria = $this->loadWithTotalCountMode(true, Criteria::TOTAL_COUNT_MODE_NONE);

        static::assertSame(Criteria::TOTAL_COUNT_MODE_NONE, $criteria->getTotalCountMode());
    }

    /**
     * @return iterable<string, array{bool, int, int}>
     */
    public static function totalCountModeProvider(): iterable
    {
        yield 'limit applied by the server' => [true, Criteria::TOTAL_COUNT_MODE_NONE, Criteria::TOTAL_COUNT_MODE_EXACT];
        yield 'limit requested by the client' => [false, Criteria::TOTAL_COUNT_MODE_NONE, Criteria::TOTAL_COUNT_MODE_NONE];
        yield 'count mode requested by the client' => [true, Criteria::TOTAL_COUNT_MODE_NEXT_PAGES, Criteria::TOTAL_COUNT_MODE_NEXT_PAGES];
    }

    public function testPublishesExtension(): void
    {
        $criteria = new Criteria();
        $context = Generator::generateSalesChannelContext();
        $customer = new CustomerEntity();
        $response = static::createStub(ListAddressRouteResponse::class);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('list-address-route.load.pre', static function (ListAddressRouteExtension $extension) use ($criteria, $context, $customer, $response): void {
            static::assertSame(['criteria' => $criteria, 'context' => $context, 'customer' => $customer], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new ListAddressRoute(
            static::createStub(SalesChannelRepository::class),
            static::createStub(EventDispatcherInterface::class),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->load($criteria, $context, $customer));
    }

    public function testPublishesTheCountedTotalModeToTheExtension(): void
    {
        $criteria = new Criteria();
        $criteria->addState(RequestCriteriaBuilder::STATE_NO_EXPLICIT_LIMIT_IN_REQUEST);
        $context = Generator::generateSalesChannelContext();
        $customer = new CustomerEntity();
        $response = static::createStub(ListAddressRouteResponse::class);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('list-address-route.load.pre', static function (ListAddressRouteExtension $extension) use ($response): void {
            static::assertSame(Criteria::TOTAL_COUNT_MODE_EXACT, $extension->criteria->getTotalCountMode());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new ListAddressRoute(
            static::createStub(SalesChannelRepository::class),
            static::createStub(EventDispatcherInterface::class),
            new ExtensionDispatcher($dispatcher),
        );

        static::assertSame($response, $route->load($criteria, $context, $customer));
    }

    private function loadWithTotalCountMode(bool $limitNotRequested, int $requestedMode): Criteria
    {
        $criteria = new Criteria();
        $criteria->setTotalCountMode($requestedMode);
        if ($limitNotRequested) {
            $criteria->addState(RequestCriteriaBuilder::STATE_NO_EXPLICIT_LIMIT_IN_REQUEST);
        }

        $context = Generator::generateSalesChannelContext();
        $customer = $context->getCustomer();
        static::assertNotNull($customer);

        $searchResult = static::createStub(EntitySearchResult::class);
        $searchResult->method('getEntities')->willReturn(new CustomerAddressCollection());
        $this->addressRepository->method('search')->willReturn($searchResult);

        $this->route->load($criteria, $context, $customer);

        return $criteria;
    }
}
