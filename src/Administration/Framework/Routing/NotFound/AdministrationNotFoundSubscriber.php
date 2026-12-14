<?php declare(strict_types=1);

namespace Shopware\Administration\Framework\Routing\NotFound;

use Shopware\Administration\Framework\Routing\AdministrationRouteScope;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('framework')]
readonly class AdministrationNotFoundSubscriber implements EventSubscriberInterface
{
    /**
     * @internal
     */
    public function __construct(
        private ContainerInterface $container,
        // @deprecated tag:v6.8.0 - Remove the path argument and use AdministrationRouteScope::ALLOWED_PATH.
        private string $adminPath = AdministrationRouteScope::ALLOWED_PATH,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => 'onError',
        ];
    }

    public function onError(ExceptionEvent $event): void
    {
        $path = $event->getRequest()->getPathInfo();
        $isAdminPath = str_starts_with($path, '/' . $this->adminPath);

        $is404StatusCode = $event->getThrowable() instanceof HttpException && $event->getThrowable()->getStatusCode() === Response::HTTP_NOT_FOUND;

        if (!$is404StatusCode || !$isAdminPath) {
            return;
        }

        $event->setResponse(
            new Response($this->container->get('twig')->render('@Administration/administration/error-404.html.twig'))
        );
    }
}
