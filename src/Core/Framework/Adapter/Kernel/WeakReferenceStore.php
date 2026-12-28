<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Kernel;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;

/**
 * {@see HttpCache} registers a shutdown function that keeps its store until the process ends. Handing it this
 * store keeps only a weak reference alive, so the real store and the container behind it can be released.
 *
 * @internal
 */
#[Package('framework')]
final class WeakReferenceStore implements StoreInterface
{
    /**
     * @var \WeakReference<StoreInterface>
     */
    private readonly \WeakReference $store;

    public function __construct(StoreInterface $store)
    {
        $this->store = \WeakReference::create($store);
    }

    public function lookup(Request $request): ?Response
    {
        return $this->store->get()?->lookup($request);
    }

    public function write(Request $request, Response $response): string
    {
        return $this->store->get()?->write($request, $response) ?? '';
    }

    public function invalidate(Request $request): void
    {
        $this->store->get()?->invalidate($request);
    }

    public function lock(Request $request): bool|string
    {
        return $this->store->get()?->lock($request) ?? false;
    }

    public function unlock(Request $request): bool
    {
        return $this->store->get()?->unlock($request) ?? false;
    }

    public function isLocked(Request $request): bool
    {
        return $this->store->get()?->isLocked($request) ?? false;
    }

    public function purge(string $url): bool
    {
        return $this->store->get()?->purge($url) ?? false;
    }

    public function cleanup(): void
    {
        $this->store->get()?->cleanup();
    }
}
