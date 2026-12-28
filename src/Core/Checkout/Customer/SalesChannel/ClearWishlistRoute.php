<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\SalesChannel;

use Shopware\Core\Checkout\Customer\Aggregate\CustomerWishlist\CustomerWishlistCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerWishlistProduct\CustomerWishlistProductCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerWishlistProduct\CustomerWishlistProductEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Event\WishlistClearedEvent;
use Shopware\Core\Checkout\Customer\Event\WishlistProductRemovedEvent;
use Shopware\Core\Checkout\Customer\Extension\ClearWishlistRouteExtension;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\NoContentResponse;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('checkout')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class ClearWishlistRoute
{
    /**
     * @param EntityRepository<CustomerWishlistCollection> $wishlistRepository
     * @param EntityRepository<CustomerWishlistProductCollection> $wishlistProductRepository
     */
    public function __construct(
        private readonly EntityRepository $wishlistRepository,
        private readonly EntityRepository $wishlistProductRepository,
        private readonly SystemConfigService $systemConfigService,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ExtensionDispatcher $extensions
    ) {
    }

    #[Route(
        path: '/store-api/customer/wishlist',
        name: 'store-api.customer.wishlist.clear',
        defaults: [PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true],
        methods: [Request::METHOD_DELETE]
    )]
    public function clear(SalesChannelContext $context, CustomerEntity $customer): NoContentResponse
    {
        return $this->extensions->publish(
            name: ClearWishlistRouteExtension::NAME,
            extension: new ClearWishlistRouteExtension($context, $customer),
            function: $this->_clear(...),
        );
    }

    private function _clear(SalesChannelContext $context, CustomerEntity $customer): NoContentResponse
    {
        if (!$this->systemConfigService->get('core.cart.wishlistEnabled', $context->getSalesChannelId())) {
            throw CustomerException::customerWishlistNotActivated();
        }

        $criteria = (new Criteria())
            ->setLimit(1)
            ->addFilter(
                new EqualsFilter('customerId', $customer->getId()),
                new EqualsFilter('salesChannelId', $context->getSalesChannelId()),
            );

        $wishlistId = $this->wishlistRepository->searchIds($criteria, $context->getContext())->firstId();
        if ($wishlistId === null) {
            return new NoContentResponse();
        }

        $criteria = (new Criteria())->addFilter(new EqualsFilter('wishlistId', $wishlistId));

        $wishlistProducts = $this->wishlistProductRepository->search($criteria, $context->getContext())->getEntities();
        if ($wishlistProducts->count() === 0) {
            return new NoContentResponse();
        }

        $this->wishlistProductRepository->delete(
            array_values($wishlistProducts->map(static fn (CustomerWishlistProductEntity $wishlistProduct): array => ['id' => $wishlistProduct->getId()])),
            $context->getContext()
        );

        foreach ($wishlistProducts as $wishlistProduct) {
            $this->eventDispatcher->dispatch(new WishlistProductRemovedEvent($wishlistId, $wishlistProduct->getProductId(), $context));
        }

        $this->eventDispatcher->dispatch(new WishlistClearedEvent($wishlistId, $context));

        return new NoContentResponse();
    }
}
