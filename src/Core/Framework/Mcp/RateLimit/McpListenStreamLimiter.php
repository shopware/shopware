<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\RateLimit;

use Mcp\Schema\JsonRpc\Error;
use Mcp\Server\Stateless\StatelessProtocol;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Authentication\McpPrincipalResolver;
use Shopware\Core\Framework\Mcp\McpProtocolEra;
use Shopware\Core\Framework\Util\Exception\JsonDecodingException;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Util\Json;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Caps the `subscriptions/listen` streams of the stateless era that one principal keeps open at the same time.
 * Each open stream holds a PHP worker for the subscription lifetime of 25 seconds, so without a cap one
 * integration could take every worker of the pool.
 *
 * A stream holds one of `shopware.mcp.listen_streams_per_principal` slot locks and releases it when its response
 * has been sent. The locks come from the shared lock factory: flock by default, which counts per host, or the store
 * of `LOCK_DSN` (for example Redis) to count across hosts. It is a bounded lock, not a registry of streams.
 */
#[Package('framework')]
class McpListenStreamLimiter
{
    /**
     * Expiry of a slot in an expiring lock store, as a backstop when a worker dies before it releases the slot.
     * It is longer than the subscription lifetime of 25 seconds (`McpServerBuilderCompilerPass::SUBSCRIPTION_LIFETIME`).
     * flock has no expiry: the operating system releases the lock with the process.
     */
    public const SLOT_TTL = 30.0;

    /**
     * Seconds a refused client waits: by then each open stream has reached the end of its subscription lifetime.
     */
    public const RETRY_AFTER = 25;

    /**
     * @internal
     */
    public function __construct(
        private readonly LockFactory $lockFactory,
        private readonly int $streamsPerPrincipal,
        private readonly McpPrincipalResolver $principalResolver = new McpPrincipalResolver(),
    ) {
    }

    /**
     * Runs $handle for every request. For a listen stream it first takes a slot of the principal and holds it
     * until the streamed response is sent; when all slots are taken, the stream is refused before it opens.
     *
     * @param \Closure(): Response $handle
     */
    public function limit(Request $request, \Closure $handle): Response
    {
        if (!$this->isListenStream($request)) {
            return $handle();
        }

        $slot = $this->acquireSlot($this->principal($request));
        if ($slot === null) {
            return $this->refuse($request);
        }

        try {
            $response = $handle();
        } catch (\Throwable $e) {
            $slot->release();

            throw $e;
        }

        $callback = $response instanceof StreamedResponse ? $response->getCallback() : null;
        if ($callback === null) {
            // An error answer instead of a stream holds no worker.
            $slot->release();

            return $response;
        }

        \assert($response instanceof StreamedResponse);
        $response->setCallback(static function () use ($callback, $slot): void {
            try {
                $callback();
            } finally {
                $slot->release();
            }
        });

        return $response;
    }

    private function isListenStream(Request $request): bool
    {
        if (!$request->isMethod(Request::METHOD_POST) || !McpProtocolEra::isStateless($request)) {
            return false;
        }

        try {
            $message = Json::decodeToArray($request->getContent());
        } catch (JsonDecodingException) {
            return false;
        }

        return ($message['method'] ?? null) === StatelessProtocol::LISTEN_METHOD;
    }

    /**
     * The same key as the Admin API rate limit: an integration shares its slots across the users it acts for.
     */
    private function principal(Request $request): string
    {
        return $this->principalResolver->resolveIgnoringActingUser($request)
            ?: $request->getClientIp()
            ?: 'unknown';
    }

    private function acquireSlot(string $principal): ?LockInterface
    {
        $prefix = 'mcp-listen-' . Hasher::hash($principal) . '-';

        for ($slot = 0; $slot < $this->streamsPerPrincipal; ++$slot) {
            $lock = $this->lockFactory->createLock($prefix . $slot, self::SLOT_TTL);
            if ($lock->acquire()) {
                return $lock;
            }
        }

        return null;
    }

    private function refuse(Request $request): JsonResponse
    {
        try {
            $id = Json::decodeToArray($request->getContent())['id'] ?? null;
        } catch (JsonDecodingException) {
            $id = null;
        }

        $error = Error::forServerError(
            \sprintf(
                'Too many open subscriptions/listen streams: at most %d per client are allowed at the same time. Close one or retry later.',
                $this->streamsPerPrincipal,
            ),
            \is_string($id) || \is_int($id) ? $id : null,
        );

        return new JsonResponse($error, Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) self::RETRY_AFTER]);
    }
}
