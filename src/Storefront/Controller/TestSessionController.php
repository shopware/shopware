<?php declare(strict_types=1);

namespace Shopware\Storefront\Controller;

use Shopware\Core\Checkout\TestOrder\CheckoutTestMode;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Checkout\TestOrder\TestSessionMarkerCookie;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Starts and ends test sessions: while the storefront session is marked for a sales channel,
 * every order placed in that sales channel becomes a test order, see {@see CheckoutTestMode}.
 *
 * @internal
 * Do not use direct or indirect repository calls in a controller. Always use a store-api route to get or put data
 */
#[Package('checkout')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class TestSessionController extends StorefrontController
{
    /**
     * @internal
     */
    public function __construct(private readonly TestSessionTokenGenerator $tokenGenerator)
    {
    }

    /**
     * The Administration posts the token from another site, so the browser does not send the session cookie
     * and the test session starts in a new storefront session, like the customer imitation does.
     *
     * Both routes stay reachable in maintenance mode: a POST cannot follow the redirect to the maintenance page,
     * which only answers GET, and would loop. The test session itself does not pass maintenance mode.
     */
    #[Route(
        path: '/test-session/start',
        name: 'frontend.test-session.start',
        defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true, PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE => true],
        methods: [Request::METHOD_POST],
    )]
    public function start(Request $request, SalesChannelContext $context): Response
    {
        $salesChannelId = $context->getSalesChannelId();

        try {
            $this->tokenGenerator->verify($request->request->getString('token'), $salesChannelId);
        } catch (TestOrderException) {
            $this->addFlash(self::DANGER, $this->trans('checkout.testSession.startError'));

            return $this->redirectToRoute('frontend.home.page');
        }

        $request->getSession()->set(CheckoutTestMode::SESSION_KEY, $salesChannelId);

        $response = $this->redirectToRoute('frontend.home.page');
        TestSessionMarkerCookie::set($request, $response);

        return $response;
    }

    #[Route(
        path: '/test-session/end',
        name: 'frontend.test-session.end',
        defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true, PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE => true],
        methods: [Request::METHOD_POST],
    )]
    public function end(Request $request): Response
    {
        $request->getSession()->remove(CheckoutTestMode::SESSION_KEY);

        $this->addFlash(self::SUCCESS, $this->trans('checkout.testSession.endSuccess'));

        $referer = $this->getShopReferer($request);
        $response = $referer !== null ? $this->redirect($referer) : $this->redirectToRoute('frontend.home.page');
        TestSessionMarkerCookie::expire($request, $response);

        return $response;
    }

    /**
     * The page the test session was ended on, as long as it belongs to this storefront, so the end redirects nowhere else.
     */
    private function getShopReferer(Request $request): ?string
    {
        $referer = $request->headers->get('referer');
        $storefrontUrl = $request->attributes->get(RequestTransformer::STOREFRONT_URL);

        if ($referer === null || !\is_string($storefrontUrl) || $storefrontUrl === '') {
            return null;
        }

        $storefrontUrl = rtrim($storefrontUrl, '/');

        if ($referer === $storefrontUrl
            || str_starts_with($referer, $storefrontUrl . '/')
            || str_starts_with($referer, $storefrontUrl . '?')
        ) {
            return $referer;
        }

        return null;
    }
}
