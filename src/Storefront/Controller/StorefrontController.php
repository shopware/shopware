<?php declare(strict_types=1);

namespace Shopware\Storefront\Controller;

use Shopware\Core\Checkout\Cart\Address\Error\AddressErrorInterface;
use Shopware\Core\Checkout\Cart\Address\Error\VatIdMissingError;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Error\ErrorRoute;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotEligibleError;
use Shopware\Core\Content\Media\MediaUrlPlaceholderHandlerInterface;
use Shopware\Core\Content\Product\Exception\ProductListingPageOutOfRangeException;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\ContentSystem\Output\Struct\ContentPage;
use Shopware\Core\Framework\ContentSystem\SalesChannel\AbstractContentRoute;
use Shopware\Core\Framework\ContentSystem\SalesChannel\ContentRouteResponse;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RequestTransformerInterface;
use Shopware\Core\Framework\Script\Execution\Hook;
use Shopware\Core\Framework\Script\Execution\ScriptExecutor;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Profiling\Profiler;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Controller\Exception\StorefrontException;
use Shopware\Storefront\Event\StorefrontRedirectEvent;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Shopware\Storefront\Framework\Routing\Router;
use Shopware\Storefront\Framework\Twig\Extension\IconCacheTwigFilter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

#[Package('discovery')]
abstract class StorefrontController extends AbstractController
{
    public const SUCCESS = 'success';
    public const DANGER = 'danger';
    public const INFO = 'info';
    public const WARNING = 'warning';

    public static function getSubscribedServices(): array
    {
        $services = parent::getSubscribedServices();

        $services['twig'] = Environment::class;
        $services['event_dispatcher'] = EventDispatcherInterface::class;
        $services[SystemConfigService::class] = SystemConfigService::class;
        $services[TemplateFinder::class] = TemplateFinder::class;
        $services[SeoUrlPlaceholderHandlerInterface::class] = SeoUrlPlaceholderHandlerInterface::class;
        $services[MediaUrlPlaceholderHandlerInterface::class] = MediaUrlPlaceholderHandlerInterface::class;
        $services[ScriptExecutor::class] = ScriptExecutor::class;
        $services['translator'] = TranslatorInterface::class;
        $services[RequestTransformerInterface::class] = RequestTransformerInterface::class;
        $services[AbstractContentRoute::class] = AbstractContentRoute::class;

        return $services;
    }

    protected function loadContentPage(string $path, Request $request, SalesChannelContext $context): ?ContentPage
    {
        try {
            $contentPageResponse = $this->container->get(AbstractContentRoute::class)->load($path, $request, $context);
        } catch (ProductListingPageOutOfRangeException $e) {
            throw $e;
        } catch (\Exception) {
            return null;
        }

        if (!$contentPageResponse instanceof ContentRouteResponse) {
            return null;
        }

        return $contentPageResponse->getContentPage();
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function renderStorefront(string $view, array $parameters = []): Response
    {
        $request = $this->container->get('request_stack')->getCurrentRequest();

        if ($request === null) {
            throw StorefrontException::noRequestProvided();
        }

        $salesChannelContext = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

        $event = new StorefrontRenderEvent($view, $parameters, $request, $salesChannelContext);

        $this->container->get('event_dispatcher')->dispatch($event);

        $iconCacheEnabled = $this->getSystemConfigService()->get(
            'core.storefrontSettings.iconCache',
            $event->getSalesChannelContext()->getSalesChannelId()
        ) ?? true;

        if ($iconCacheEnabled) {
            IconCacheTwigFilter::enable();
        }

        $response = Profiler::trace('twig-rendering', fn (): Response => $this->render($view, $event->getParameters(), new Response()));

        if ($iconCacheEnabled) {
            IconCacheTwigFilter::disable();
        }

        $host = $request->attributes->get(RequestTransformer::STOREFRONT_URL);

        $seoUrlReplacer = $this->container->get(SeoUrlPlaceholderHandlerInterface::class);
        $mediaUrlReplacer = $this->container->get(MediaUrlPlaceholderHandlerInterface::class);
        $content = $response->getContent();

        if ($content !== false) {
            $content = $mediaUrlReplacer->replace($content);

            $response->setContent(
                $seoUrlReplacer->replace($content, $host, $salesChannelContext)
            );
        }

        $response->headers->set('Content-Type', 'text/html');

        return $response;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function trans(string $snippet, array $parameters = []): string
    {
        return $this->container
            ->get('translator')
            ->trans($snippet, $parameters);
    }

    protected function createActionResponse(Request $request): Response
    {
        if (RequestParamHelper::get($request, 'redirectTo') || RequestParamHelper::get($request, 'redirectTo') === '') {
            $params = $this->decodeParam($request, 'redirectParameters');

            $redirectTo = RequestParamHelper::get($request, 'redirectTo');

            if ($redirectTo && \is_string($redirectTo)) {
                return $this->redirectToRoute($redirectTo, $params);
            }

            return $this->redirectToRoute('frontend.home.page', $params);
        }

        $forwardTo = RequestParamHelper::get($request, 'forwardTo');

        if ($forwardTo) {
            $params = $this->decodeParam($request, 'forwardParameters');

            if (\is_string($forwardTo)) {
                return $this->forwardToRoute($forwardTo, [], $params);
            }

            return $this->forwardToRoute('frontend.home.page', [], $params);
        }

        return new Response();
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $routeParameters
     */
    protected function forwardToRoute(string $routeName, array $attributes = [], array $routeParameters = []): Response
    {
        $router = $this->container->get('router');

        try {
            $url = $this->generateUrl($routeName, $routeParameters, Router::PATH_INFO);
        } catch (RouteNotFoundException $e) {
            throw StorefrontException::routeNotFound($routeName, $e);
        }

        // for the route matching the request method is set to "GET" because
        // this method is not ought to be used as a post passthrough
        // rather it shall return templates or redirects to display results of the request ahead
        $method = $router->getContext()->getMethod();
        $router->getContext()->setMethod(Request::METHOD_GET);

        $route = $router->match($url);
        $router->getContext()->setMethod($method);

        $request = $this->container->get('request_stack')->getCurrentRequest();

        if ($request === null) {
            throw StorefrontException::noRequestProvided();
        }

        $attributes = array_merge(
            $this->container->get(RequestTransformerInterface::class)->extractInheritableAttributes($request),
            $route,
            $attributes,
            // in the case of virtual urls (localhost/de) we need to skip the request transformer matching, otherwise the virtual url (/de) is stripped out, and we cannot find any sales channel
            // so we set the `skip-transformer` attribute, which is checked in the HttpKernel before the request transformer is set
            ['_route_params' => $routeParameters, 'sw-skip-transformer' => true]
        );

        return $this->forward($route['_controller'], $attributes, $routeParameters);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeParam(Request $request, string $param): array
    {
        $params = RequestParamHelper::get($request, $param);

        if (\is_string($params)) {
            try {
                $params = json_decode($params, true, flags: \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $params = [];
            }
        }

        return \is_array($params) ? $params : [];
    }

    protected function addCartErrors(Cart $cart, ?\Closure $filter = null): void
    {
        $errors = $cart->getErrors();
        if ($filter !== null) {
            $errors = $errors->filter($filter);
        }

        $groups = [
            'info' => $errors->getNotices(),
            'warning' => $errors->getWarnings(),
            'danger' => $errors->getErrors(),
        ];

        $request = $this->container->get('request_stack')->getMainRequest();
        $exists = [];

        /** @phpstan-ignore shopware.unsafeRequestHasSession (using $skipIfUninitialized = false as session will be started intentionally later; this can take the PHP session lock and is limited to storefront flash handling inspecting the flash bag.) */
        if ($request && $request->hasSession() && $request->getSession() instanceof FlashBagAwareSessionInterface) {
            $exists = $request->getSession()->getFlashBag()->peekAll();
        }

        $flat = [];
        foreach ($exists as $messages) {
            $flat = array_merge($flat, $messages);
        }

        foreach ($groups as $type => $errorGroup) {
            foreach ($errorGroup as $error) {
                $parameters = [];

                foreach ($error->getParameters() as $key => $value) {
                    $parameters['%' . $key . '%'] = $value;
                }

                Feature::callSilentIfInactive('v6.8.0.0', function () use (&$parameters, $error): void {
                    if ($error->getRoute() instanceof ErrorRoute) {
                        $parameters['%url%'] = $this->generateUrl(
                            $error->getRoute()->getKey(),
                            $error->getRoute()->getParams()
                        );
                    }
                });

                if ($error instanceof AddressErrorInterface && $error->getAddressId() !== null) {
                    $parameters['%url%'] = $this->generateUrl('frontend.account.address.edit.page', [
                        'addressId' => $error->getAddressId(),
                        'redirectTo' => $request?->attributes->get('_route'),
                    ]);
                }

                if ($error instanceof VatIdMissingError) {
                    $parameters['%url%'] = $this->generateUrl('frontend.account.profile.page', [
                        'redirectTo' => 'frontend.checkout.confirm.page',
                    ]);
                }

                $translatedMessage = $this->trans('checkout.' . $error->getMessageKey(), $parameters);

                if ($error instanceof PromotionNotEligibleError && $error->getRuleIds() !== []) {
                    foreach ($error->getRuleIds() as $ruleId) {
                        $ruleSpecificKey = 'checkout.promotion-not-eligible-' . $ruleId;
                        $candidate = $this->trans($ruleSpecificKey, $parameters);
                        if ($candidate !== $ruleSpecificKey) {
                            $translatedMessage = $candidate;
                            break;
                        }
                    }
                }

                $error->setTranslatedMessage($translatedMessage);

                if (\in_array($translatedMessage, $flat, true)) {
                    continue;
                }

                $this->addFlash($type, $translatedMessage);
            }
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function redirectToRoute(string $route, array $parameters = [], int $status = Response::HTTP_FOUND): RedirectResponse
    {
        $event = new StorefrontRedirectEvent($route, $parameters, $status);
        $this->container->get('event_dispatcher')->dispatch($event);

        try {
            return parent::redirectToRoute($event->getRoute(), $event->getParameters(), $event->getStatus());
        } catch (RouteNotFoundException $e) {
            throw StorefrontException::routeNotFound($route, $e);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function renderView(string $view, array $parameters = []): string
    {
        $view = $this->getTemplateFinder()->find($view);

        try {
            return $this->container->get('twig')->render($view, $parameters);
        } catch (LoaderError|RuntimeError|SyntaxError $e) {
            throw StorefrontException::renderViewException($view, $e, $parameters);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        $content = $this->renderView($view, $parameters);

        $response ??= new Response();

        $response->setContent($content);

        return $response;
    }

    protected function getTemplateFinder(): TemplateFinder
    {
        return $this->container->get(TemplateFinder::class);
    }

    protected function hook(Hook $hook): void
    {
        $this->container->get(ScriptExecutor::class)->execute($hook);
    }

    protected function getSystemConfigService(): SystemConfigService
    {
        return $this->container->get(SystemConfigService::class);
    }

    /**
     * Because some email-clients try to fetch previews for links in mails,
     * they send a HEAD-request. But because Symfony is routing HEAD-requests
     * as GET-requests, a subscriber would be confirmed without clicking the link,
     * only by the HEAD-request.
     * To determine if the current request is a "HEAD" request or a "GET" request, this
     * helper method exists.
     *
     * Beware: $request->getMethod() or $request->getRealMethod() will both return "GET".
     */
    protected function isHeadRequest(): bool
    {
        return isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'HEAD';
    }
}
