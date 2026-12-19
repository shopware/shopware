<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder\Api;

use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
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
    private const START_PATH = '/test-session/start';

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
     * Issues a token that starts a test session in the sales channel, with one start URL per domain of a storefront.
     */
    #[Route(
        path: '/api/_action/test-session/{salesChannelId}',
        name: 'api.action.test-session.create',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['order:create:test']],
        methods: [Request::METHOD_POST]
    )]
    public function create(string $salesChannelId, Context $context): JsonResponse
    {
        $criteria = new Criteria([$salesChannelId]);
        $criteria->getAssociation('domains')->addSorting(new FieldSorting('url'));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->get($salesChannelId);

        if ($salesChannel === null) {
            throw TestOrderException::testSessionSalesChannelNotFound($salesChannelId);
        }

        if (!$this->capabilityRegistry->isTransactional($salesChannel->getTypeId())) {
            throw TestOrderException::testSessionSalesChannelWithoutCheckout($salesChannelId);
        }

        $token = $this->tokenGenerator->create($salesChannelId);

        // only a storefront serves the start route; a headless frontend sends the token in the Store API header instead
        $domains = [];
        if ($salesChannel->getTypeId() === Defaults::SALES_CHANNEL_TYPE_STOREFRONT) {
            foreach ($salesChannel->getDomains() ?? [] as $domain) {
                $url = $domain->getUrl();
                if (!str_starts_with($url, 'https://') && !str_starts_with($url, 'http://')) {
                    continue;
                }

                $domains[] = [
                    'id' => $domain->getId(),
                    'url' => $url,
                    'startUrl' => rtrim($url, '/') . self::START_PATH,
                ];
            }
        }

        return new JsonResponse([
            'token' => $token['token'],
            'expiresAt' => $token['expiresAt']->format(\DATE_ATOM),
            'domains' => $domains,
        ]);
    }
}
