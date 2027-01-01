<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder\Api;

use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Capability\SalesChannelTypeCapabilityRegistry;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('checkout')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
final class TestSessionController extends AbstractController
{
    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly EntityRepository $salesChannelRepository,
        private readonly TestSessionTokenGenerator $tokenGenerator,
        private readonly SalesChannelTypeCapabilityRegistry $capabilityRegistry,
    ) {
    }

    /**
     * Issues a token that starts a test session in the sales channel: a storefront takes it in its start route,
     * the Store API as a header on every request.
     */
    #[Route(
        path: '/api/_action/test-session/{salesChannelId}',
        name: 'api.action.test-session.create',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['order:create:test']],
        methods: [Request::METHOD_POST]
    )]
    public function create(string $salesChannelId, Context $context): JsonResponse
    {
        // storefronts and the Store API only serve active sales channels
        $criteria = (new Criteria([$salesChannelId]))->addFilter(new EqualsFilter('active', true));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->get($salesChannelId);

        if ($salesChannel === null) {
            throw TestOrderException::testSessionSalesChannelNotFound($salesChannelId);
        }

        if (!$this->capabilityRegistry->isTransactional($salesChannel->getTypeId())) {
            throw TestOrderException::testSessionSalesChannelWithoutCheckout($salesChannelId);
        }

        $token = $this->tokenGenerator->create($salesChannelId);

        return new JsonResponse([
            'token' => $token['token'],
            'expiresAt' => $token['expiresAt']->format(\DATE_ATOM),
        ]);
    }
}
