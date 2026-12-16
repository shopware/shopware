<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\EventListener;

use Doctrine\DBAL\Exception\ConnectionException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('framework')]
class ResponseExceptionListener implements EventSubscriberInterface
{
    /**
     * @internal
     */
    public function __construct(private readonly bool $debug = false)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => [
                ['onKernelException', -1],
            ],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if ($request->attributes->get(SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST)) {
            return;
        }

        $exception = $event->getThrowable();
        $sensitive = $request->attributes->getBoolean(PlatformRequest::ATTRIBUTE_SENSITIVE_REQUEST);
        $response = $this->createResponse($exception, $request, $sensitive);

        if ($sensitive) {
            $response->headers->addCacheControlDirective('no-store');
        }

        // routes wrap the rate limit exception in their own, the throttled exceptions share the status and the seconds parameter
        if ($exception instanceof ShopwareHttpException
            && $exception->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS
            && \is_int($seconds = $exception->getParameter('seconds'))) {
            $response->headers->set('Retry-After', (string) max(0, $seconds));
        }

        $event->setResponse($response);
    }

    private function createResponse(\Throwable $exception, Request $request, bool $sensitive): Response
    {
        $debug = $this->debug && !$sensitive;
        if (!$debug && $exception instanceof ConnectionException) {
            if ($request->getPreferredFormat() === 'html') {
                $errorPage = (new HtmlErrorRenderer(false))->render($exception);

                return new Response($errorPage->getAsString(), $errorPage->getStatusCode(), $errorPage->getHeaders());
            }

            $exception = new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, Response::$statusTexts[Response::HTTP_INTERNAL_SERVER_ERROR], $exception);
        }

        return (new ErrorResponseFactory(redactInputValues: $sensitive))->getResponseFromException($exception, $debug);
    }
}
