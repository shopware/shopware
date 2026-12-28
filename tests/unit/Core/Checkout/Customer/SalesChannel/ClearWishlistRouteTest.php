<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerWishlist\CustomerWishlistCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerWishlistProduct\CustomerWishlistProductCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerWishlistProduct\CustomerWishlistProductEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Event\WishlistClearedEvent;
use Shopware\Core\Checkout\Customer\Event\WishlistProductRemovedEvent;
use Shopware\Core\Checkout\Customer\Extension\ClearWishlistRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\ClearWishlistRoute;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\NoContentResponse;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ClearWishlistRoute::class)]
class ClearWishlistRouteTest extends TestCase
{
    private SalesChannelContext $context;

    private CustomerEntity $customer;

    private CollectingEventDispatcher $eventDispatcher;

    private EventDispatcher $extensionEventDispatcher;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->customer = new CustomerEntity();
        $this->customer->setId('customer-id');
        $this->eventDispatcher = new CollectingEventDispatcher();
        $this->extensionEventDispatcher = new EventDispatcher();
    }

    public function testRemovesAllProductsAndDispatchesAnEventPerProductBeforeTheClearedEvent(): void
    {
        $wishlistProductRepository = $this->createWishlistProductRepository([
            $this->createWishlistProduct('wishlist-product-1', 'product-1'),
            $this->createWishlistProduct('wishlist-product-2', 'product-2'),
        ]);

        $response = $this->createRoute(['wishlist-id'], $wishlistProductRepository)->clear($this->context, $this->customer);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([[['id' => 'wishlist-product-1'], ['id' => 'wishlist-product-2']]], $wishlistProductRepository->deletes);

        static::assertEquals([
            new WishlistProductRemovedEvent('wishlist-id', 'product-1', $this->context),
            new WishlistProductRemovedEvent('wishlist-id', 'product-2', $this->context),
            new WishlistClearedEvent('wishlist-id', $this->context),
        ], $this->eventDispatcher->getEvents());
    }

    public function testSucceedsWithoutEventWhenTheCustomerHasNoWishlist(): void
    {
        $wishlistProductRepository = $this->createWishlistProductRepository([]);

        $response = $this->createRoute([], $wishlistProductRepository)->clear($this->context, $this->customer);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([], $wishlistProductRepository->deletes);
        static::assertSame([], $this->eventDispatcher->getEvents());
    }

    public function testSucceedsWithoutEventWhenTheWishlistIsEmpty(): void
    {
        $wishlistProductRepository = $this->createWishlistProductRepository([]);

        $response = $this->createRoute(['wishlist-id'], $wishlistProductRepository)->clear($this->context, $this->customer);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([], $wishlistProductRepository->deletes);
        static::assertSame([], $this->eventDispatcher->getEvents());
    }

    public function testThrowsWhenTheWishlistIsNotActivated(): void
    {
        $route = $this->createRoute(['wishlist-id'], $this->createWishlistProductRepository([]), wishlistEnabled: false);

        $this->expectExceptionObject(CustomerException::customerWishlistNotActivated());

        $route->clear($this->context, $this->customer);
    }

    public function testPublishesExtension(): void
    {
        $response = new NoContentResponse();
        $params = null;

        $this->extensionEventDispatcher->addListener('clear-wishlist-route.clear.pre', static function (ClearWishlistRouteExtension $extension) use (&$params, $response): void {
            $params = $extension->getParams();

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = $this->createRoute([], $this->createWishlistProductRepository([]));

        static::assertSame($response, $route->clear($this->context, $this->customer));
        static::assertSame(['context' => $this->context, 'customer' => $this->customer], $params);
    }

    /**
     * @param list<CustomerWishlistProductEntity> $wishlistProducts
     *
     * @return StaticEntityRepository<CustomerWishlistProductCollection>
     */
    private function createWishlistProductRepository(array $wishlistProducts): StaticEntityRepository
    {
        return new StaticEntityRepository([new CustomerWishlistProductCollection($wishlistProducts)]);
    }

    private function createWishlistProduct(string $id, string $productId): CustomerWishlistProductEntity
    {
        $wishlistProduct = new CustomerWishlistProductEntity();
        $wishlistProduct->setId($id);
        $wishlistProduct->setProductId($productId);

        return $wishlistProduct;
    }

    /**
     * @param list<string> $wishlistIds
     * @param StaticEntityRepository<CustomerWishlistProductCollection> $wishlistProductRepository
     */
    private function createRoute(array $wishlistIds, StaticEntityRepository $wishlistProductRepository, bool $wishlistEnabled = true): ClearWishlistRoute
    {
        return new ClearWishlistRoute(
            StaticEntityRepository::of(CustomerWishlistCollection::class, [$wishlistIds]),
            $wishlistProductRepository,
            new StaticSystemConfigService(['core.cart.wishlistEnabled' => $wishlistEnabled]),
            $this->eventDispatcher,
            new ExtensionDispatcher($this->extensionEventDispatcher),
        );
    }
}
