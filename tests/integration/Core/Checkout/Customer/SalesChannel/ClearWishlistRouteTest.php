<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Event\WishlistClearedEvent;
use Shopware\Core\Checkout\Customer\Event\WishlistProductRemovedEvent;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[Group('store-api')]
class ClearWishlistRouteTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private KernelBrowser $browser;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->browser = $this->createCustomSalesChannelBrowser(['id' => $this->ids->create('sales-channel')]);

        static::getContainer()->get(SystemConfigService::class)
            ->set('core.cart.wishlistEnabled', true, $this->ids->get('sales-channel'));
    }

    public function testClearsOnlyTheWishlistOfTheCustomerInTheCurrentSalesChannel(): void
    {
        $customerId = $this->login($this->browser);
        $otherCustomerId = $this->createCustomer();

        $this->createProducts();
        $this->createWishlist('wishlist', $customerId, $this->ids->get('sales-channel'));
        $this->createWishlist('wishlist-other-sales-channel', $customerId, TestDefaults::SALES_CHANNEL);
        $this->createWishlist('wishlist-other-customer', $otherCustomerId, $this->ids->get('sales-channel'));

        $removedProductIds = [];
        $clearedEvents = [];
        $eventHooks = EventHookDispatcher::fromContainer(static::getContainer());
        $eventHooks->on(WishlistProductRemovedEvent::class, static function (WishlistProductRemovedEvent $event) use (&$removedProductIds): void {
            $removedProductIds[] = $event->getProductId();
        });
        $eventHooks->on(WishlistClearedEvent::class, static function (WishlistClearedEvent $event) use (&$clearedEvents): void {
            $clearedEvents[] = $event->getWishlistId();
        });

        $this->browser->request(Request::METHOD_DELETE, '/store-api/customer/wishlist');

        static::assertSame(Response::HTTP_NO_CONTENT, $this->browser->getResponse()->getStatusCode());
        static::assertEqualsCanonicalizing([$this->ids->get('visible'), $this->ids->get('inactive')], $removedProductIds);
        static::assertSame([$this->ids->get('wishlist')], $clearedEvents);
        static::assertSame(0, $this->countWishlistProducts('wishlist'), 'Products that the load route hides must be removed as well');
        static::assertSame(2, $this->countWishlistProducts('wishlist-other-sales-channel'));
        static::assertSame(2, $this->countWishlistProducts('wishlist-other-customer'));

        $this->browser->request(Request::METHOD_GET, '/store-api/customer/wishlist');

        $content = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame($this->ids->get('wishlist'), $content['wishlist']['id'], 'The wishlist itself must be kept');
        static::assertSame([], $content['products']['elements']);
    }

    public function testKeepsOtherWishlistsWhenTheCustomerHasNoneInTheCurrentSalesChannel(): void
    {
        $customerId = $this->login($this->browser);
        $otherCustomerId = $this->createCustomer();

        $this->createProducts();
        $this->createWishlist('wishlist-other-sales-channel', $customerId, TestDefaults::SALES_CHANNEL);
        $this->createWishlist('wishlist-other-customer', $otherCustomerId, $this->ids->get('sales-channel'));

        $this->browser->request(Request::METHOD_DELETE, '/store-api/customer/wishlist');

        static::assertSame(Response::HTTP_NO_CONTENT, $this->browser->getResponse()->getStatusCode());
        static::assertSame(2, $this->countWishlistProducts('wishlist-other-sales-channel'));
        static::assertSame(2, $this->countWishlistProducts('wishlist-other-customer'));
    }

    public function testRequiresLogin(): void
    {
        $this->browser->request(Request::METHOD_DELETE, '/store-api/customer/wishlist');

        $content = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(Response::HTTP_FORBIDDEN, $this->browser->getResponse()->getStatusCode());
        static::assertSame(RoutingException::CUSTOMER_NOT_LOGGED_IN_CODE, $content['errors'][0]['code']);
    }

    private function createProducts(): void
    {
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'visible'))->price(100)->visibility($this->ids->get('sales-channel'))->build(),
            (new ProductBuilder($this->ids, 'inactive'))->price(100)->visibility($this->ids->get('sales-channel'))->active(false)->build(),
        ], Context::createDefaultContext());
    }

    private function createWishlist(string $key, string $customerId, string $salesChannelId): void
    {
        static::getContainer()->get('customer_wishlist.repository')->create([[
            'id' => $this->ids->get($key),
            'customerId' => $customerId,
            'salesChannelId' => $salesChannelId,
            'products' => [
                ['productId' => $this->ids->get('visible')],
                ['productId' => $this->ids->get('inactive')],
            ],
        ]], Context::createDefaultContext());
    }

    private function countWishlistProducts(string $wishlistKey): int
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('wishlistId', $this->ids->get($wishlistKey)));

        return static::getContainer()->get('customer_wishlist_product.repository')
            ->searchIds($criteria, Context::createDefaultContext())
            ->getTotal();
    }
}
