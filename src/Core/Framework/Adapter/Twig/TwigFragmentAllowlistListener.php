<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Allows a fragment request only when its controller is on the Twig controller allowlist.
 *
 * Symfony checks the fragment signature for a main request. An inline sub-request skips that check and copies
 * the URL into the controller and route attributes. This listener runs after that copy.
 *
 * @internal
 */
#[Package('framework')]
class TwigFragmentAllowlistListener implements EventSubscriberInterface
{
    /**
     * After {@see \Symfony\Component\HttpKernel\EventListener\FragmentListener}, which listens at priority 48.
     */
    public const REQUEST_PRIORITY = 47;

    public function __construct(
        private readonly TwigControllerAllowlist $allowlist,
        private readonly string $fragmentPath,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', self::REQUEST_PRIORITY],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ($this->fragmentPath !== rawurldecode($request->getPathInfo())) {
            return;
        }

        $this->removePrivilegedAttributes($request);

        $controller = $this->controllerName($request->attributes->get('_controller'));
        if ($controller === null || !$this->allowlist->allows($controller)) {
            throw AdapterException::twigControllerNotAllowed($controller ?? 'invalid');
        }

        $request->attributes->set('_controller', $controller);
        $request->attributes->set('_check_controller_is_allowed', true);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_TWIG_ALLOWED_CONTROLLER, true);
    }

    private function removePrivilegedAttributes(Request $request): void
    {
        foreach (TwigControllerAllowlist::PRIVILEGED_ATTRIBUTES as $attribute) {
            if ($attribute === '_controller') {
                continue;
            }

            $request->attributes->remove($attribute);
        }

        $routeParams = $request->attributes->get('_route_params');
        if (!\is_array($routeParams)) {
            return;
        }

        foreach (TwigControllerAllowlist::PRIVILEGED_ATTRIBUTES as $attribute) {
            unset($routeParams[$attribute]);
        }

        $request->attributes->set('_route_params', $routeParams);
    }

    private function controllerName(mixed $controller): ?string
    {
        if (\is_string($controller) && $controller !== '') {
            return $this->allowlist->normalize($controller);
        }

        if (
            \is_array($controller)
            && isset($controller[0], $controller[1])
            && \is_string($controller[0])
            && \is_string($controller[1])
            && $controller[0] !== ''
            && $controller[1] !== ''
        ) {
            return $this->allowlist->normalize($controller[0] . '::' . $controller[1]);
        }

        return null;
    }
}
