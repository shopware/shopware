<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Kernel;

use Shopware\Core\Framework\Event\BeforeSendResponseEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Component\HttpKernel\HttpCache\SurrogateInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
class HttpCacheKernel extends HttpCache
{
    final public const MAINTENANCE_ALLOWLIST_HEADER = 'sw-maintenance-allowlist';

    /**
     * @deprecated tag:v6.8.0 - Will be removed, use MAINTENANCE_ALLOWLIST_HEADER instead.
     */
    final public const MAINTENANCE_WHITELIST_HEADER = 'sw-maintenance-whitelist';

    /**
     * @internal
     *
     * @param array<mixed> $options
     */
    public function __construct(
        HttpKernelInterface $kernel,
        private StoreInterface $store,
        SurrogateInterface $surrogate,
        array $options,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly bool $externalReverseProxyEnabled,
    ) {
        parent::__construct($kernel, new WeakReferenceStore($this->store), $surrogate, $options);
    }

    public function getStore(): StoreInterface
    {
        return $this->store;
    }

    public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
    {
        // A system check probe never reads from or writes to the HTTP cache. A cache hit would report a page as
        // healthy without rendering it, and a probe renders under conditions no visitor reaches (e.g. it bypasses
        // the maintenance mode). Without the cache there is no surrogate capability, so ESI fragments render inline.
        if ($request->attributes->has(PlatformRequest::ATTRIBUTE_SYSTEM_CHECK_PROBE)) {
            $response = $this->getKernel()->handle($request, $type, $catch);

            $event = new BeforeSendResponseEvent($request, $response);
            $this->eventDispatcher->dispatch($event);

            return $event->getResponse();
        }

        /**
         * When we have an external reverse proxy which is ESI capable, we can't use the internal HttpCache, as it will resolve the ESI tags
         */
        if ($this->externalReverseProxyEnabled) {
            $response = $this->getKernel()->handle($request, $type, $catch);

            // Call store trigger to write the cache tags
            $this->store->write($request, $response);

            if ($request->isMethod(Request::METHOD_QUERY)) {
                // External proxies do not yet have a body-aware QUERY cache key.
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            $event = new BeforeSendResponseEvent($request, $response);
            $this->eventDispatcher->dispatch($event);

            return $event->getResponse();
        }

        // only handle main request inside http cache, because ESI tags are also interpreted as main request.
        // sub requests are requests, which are forwarded to the kernel inside the php stack
        // https://github.com/symfony/symfony/issues/51648#issuecomment-1717846894
        if ($type === HttpKernelInterface::MAIN_REQUEST) {
            $response = parent::handle($request, $type, $catch);
        } elseif ($request->attributes->has('_sw_esi')) {
            $response = parent::handle($request, $type, $catch);
        } else {
            $response = $this->getKernel()->handle($request, $type, $catch);
        }

        // @deprecated tag:v6.8.0 - the deprecated MAINTENANCE_WHITELIST_HEADER fallback will be removed
        if ($ips = $response->headers->get(self::MAINTENANCE_ALLOWLIST_HEADER) ?? $response->headers->get(self::MAINTENANCE_WHITELIST_HEADER)) {
            $ips = array_filter(explode(',', $ips));

            if (IpUtils::checkIp((string) $request->getClientIp(), $ips)) {
                $response = $this->getKernel()->handle($request, $type, $catch);
            }
        }

        $response->headers->remove(self::MAINTENANCE_ALLOWLIST_HEADER);
        // @deprecated tag:v6.8.0 - the deprecated MAINTENANCE_WHITELIST_HEADER removal will be removed
        $response->headers->remove(self::MAINTENANCE_WHITELIST_HEADER);

        $event = new BeforeSendResponseEvent($request, $response);
        $this->eventDispatcher->dispatch($event);

        return $event->getResponse();
    }
}
