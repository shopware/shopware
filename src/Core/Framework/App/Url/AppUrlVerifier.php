<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Url;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Package('framework')]
class AppUrlVerifier implements ResetInterface
{
    public const VERIFICATION_RESULT_CACHE_KEY = 'app_url_verification_result';

    private const NON_HARD_FAIL_TTL = 60 * 60 * 24; // 24h
    private const INITIAL_SOFT_FAIL_BACKOFF = 60; // 1 minute
    private const MAX_SOFT_FAIL_BACKOFF = 60 * 60; // 1 hour
    private const VERIFY_PATH = '/api/app-system/shop/verify';

    private ?VerificationState $pass = null;

    public function __construct(
        private readonly string $appEnv,
        private readonly string $shopwareVersion,
        private readonly CacheItemPoolInterface&CacheInterface $cache,
        private readonly HttpClientInterface $httpClient,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly string $appUrl,
        private readonly bool $appUrlCheckDisabled,
        private readonly AppUrlVerificationTokenStorage $tokenStorage,
    ) {
    }

    public function getCurrentState(): ?VerificationState
    {
        $item = $this->cache->getItem(self::VERIFICATION_RESULT_CACHE_KEY);

        if ($item->isHit()) {
            return $item->get();
        }

        return null;
    }

    /**
     * Verify the shops APP_URL in any environment, ignoring the stored result of previous verification attempts.
     * A pass is reused until the service is reset.
     */
    public function forceVerify(): VerificationState
    {
        if ($this->pass !== null) {
            return $this->pass;
        }

        $lock = $this->lockFactory->createLock('app-url-verification-force', 10);

        try {
            $lock->acquire(true);
        } catch (LockException $e) {
            return $this->recordLockFailure($e);
        }

        try {
            $state = $this->performVerification();
        } finally {
            $this->releaseLock($lock);
        }

        if ($state->is(VerificationStatus::PASS)) {
            $this->pass = $state;
        }

        return $state;
    }

    /**
     * Attempt to verify the shops APP_URL, however, if we have a cache hit for a previous verification attempt,
     * and the result is a pass, we don't perform the verification.
     *
     * Note: for non-prod environments we skip the verification entirely
     */
    public function verify(): bool
    {
        if ($this->appEnv !== 'prod') {
            return true;
        }

        $lock = $this->lockFactory->createLock('app-url-verification', 10);

        try {
            if (!$lock->acquire()) {
                // another verification is running, let app communications continue
                return true;
            }
        } catch (LockException $e) {
            return $this->recordLockFailure($e)->isNotHardFail();
        }

        try {
            $state = $this->getCurrentState();

            if ($state === null) {
                // first attempt
                $state = $this->performVerification();

                return $state->isNotHardFail();
            }

            return match ($state->status) {
                VerificationStatus::PASS => true,
                VerificationStatus::HARD_FAIL => false,
                VerificationStatus::SOFT_FAIL => $this->handleSoftFail($state),
            };
        } catch (\Exception) {
            // we should not blow up here on any account
            return true;
        } finally {
            $this->releaseLock($lock);
        }
    }

    public function verifyForAdministration(): bool
    {
        if ($this->appUrlCheckDisabled) {
            return true;
        }

        return $this->verify();
    }

    public function verifyForRegistration(): void
    {
        [$status, $info, $statusCode, $body] = $this->executeVerify();

        if ($status !== VerificationStatus::HARD_FAIL || $this->isAnsweredByAnOlderShopwareVersion($statusCode, $body)) {
            return;
        }

        throw AppException::appUrlFailedVerification(new VerificationState($this->appUrl, $status, 1, $this->clock->now(), $info, $statusCode));
    }

    /**
     * Finalize verification, check if the given token and key matches what is stored.
     */
    public function completeVerification(string $runId, string $token): bool
    {
        $storedToken = $this->tokenStorage->get($runId);

        if ($storedToken === null) {
            return false;
        }

        if (\strlen($storedToken) !== 32 || \strlen($token) !== 32) {
            return false;
        }

        return hash_equals($storedToken, $token);
    }

    public function reset(): void
    {
        $this->pass = null;
    }

    private function handleSoftFail(VerificationState $previousState): bool
    {
        $wait = $this->backoffForTry($previousState->numTries);
        if ($previousState->isInBackoff($this->clock->now(), $wait)) {
            // still backing off, let communication continue
            return true;
        }

        $state = $this->performVerification($previousState->numTries + 1);

        return $state->isNotHardFail();
    }

    private function backoffForTry(int $numTries): int
    {
        $exponent = max(0, $numTries - 1);
        $wait = self::INITIAL_SOFT_FAIL_BACKOFF * (2 ** $exponent);

        return min(self::MAX_SOFT_FAIL_BACKOFF, $wait);
    }

    private function recordLockFailure(LockException $e): VerificationState
    {
        return $this->record(new VerificationState($this->appUrl, VerificationStatus::SOFT_FAIL, 1, $this->clock->now(), 'Could not acquire the verification lock: ' . $e->getMessage(), statusCode: null));
    }

    private function releaseLock(LockInterface $lock): void
    {
        try {
            $lock->release();
        } catch (LockException) {
        }
    }

    private function performVerification(int $tries = 1): VerificationState
    {
        [$status, $info, $statusCode] = $this->executeVerify();

        return $this->record(new VerificationState($this->appUrl, $status, $tries, $this->clock->now(), $info, $statusCode));
    }

    private function record(VerificationState $state): VerificationState
    {
        $this->persist($state);

        if (!$state->is(VerificationStatus::PASS)) {
            $this->logger->info(\sprintf('App URL verification failed with status: "%s"', $state->status->name), [
                'info' => $state->info,
                'numTries' => $state->numTries,
            ]);
        }

        return $state;
    }

    private function persist(VerificationState $state): void
    {
        $item = $this->cache->getItem(self::VERIFICATION_RESULT_CACHE_KEY);
        $item->set($state);

        if ($state->is(VerificationStatus::HARD_FAIL)) {
            $item->expiresAt(null); // never expire
        } else {
            $item->expiresAfter(self::NON_HARD_FAIL_TTL);
        }

        $this->cache->save($item);
    }

    /**
     * @return array{0: VerificationStatus, 1: string|null, 2: int|null, 3: string|null}
     */
    private function executeVerify(): array
    {
        try {
            $url = $this->buildVerificationUrl();
        } catch (AppException $e) {
            return [VerificationStatus::HARD_FAIL, $e->getMessage(), null, null];
        }

        $runId = bin2hex(random_bytes(8));
        $token = bin2hex(random_bytes(16));
        $this->tokenStorage->save($runId, $token);

        try {
            $response = $this->httpClient->request(
                'GET',
                $url,
                $this->buildRequestOptions($runId, $token)
            );

            // trigger exceptions for any 300-599 response (getContent() throws)
            $response->getContent();

            $status = $response->getStatusCode();

            if ($status === Response::HTTP_NO_CONTENT) {
                return [VerificationStatus::PASS, null, $status, null];
            }

            // Treat any unexpected non-204 success as hard fail
            $info = $this->extractInfo($response);

            return [VerificationStatus::HARD_FAIL, $info, $status, $response->getContent(false)];
        } catch (HttpExceptionInterface $e) {
            // 300-599
            $info = $this->extractInfo($e->getResponse());

            if (
                $e->getResponse()->getStatusCode() >= Response::HTTP_INTERNAL_SERVER_ERROR
                || $e->getResponse()->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS
            ) {
                // Server errors and rate-limiting are often transient, soft fail
                return [VerificationStatus::SOFT_FAIL, $info, $e->getResponse()->getStatusCode(), $e->getResponse()->getContent(false)];
            }

            // 3xx and 4xx are treated as hard fails
            return [VerificationStatus::HARD_FAIL, $info, $e->getResponse()->getStatusCode(), $e->getResponse()->getContent(false)];
        } catch (TransportExceptionInterface $e) {
            return [VerificationStatus::SOFT_FAIL, 'Failed to connect to APP_URL: ' . $e->getMessage(), null, null];
        } catch (\Throwable $e) {
            return [VerificationStatus::HARD_FAIL, $e->getMessage(), null, null];
        } finally {
            $this->tokenStorage->delete($runId);
        }
    }

    private function extractInfo(ResponseInterface $response): string
    {
        $status = $response->getStatusCode();
        $body = $response->getContent(false);
        $trimmedBody = \strlen($body) > 500 ? \substr($body, 0, 500) . ' ...' : $body;

        return \sprintf('Unexpected response from APP_URL verification endpoint: HTTP code: "%d" body: "%s"', $status, $trimmedBody);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRequestOptions(string $runId, string $token): array
    {
        return [
            'max_redirects' => 1,
            'timeout' => 2.0,
            'query' => ['runId' => $runId, 'token' => $token],
            'headers' => [
                'Cache-Control' => 'no-store, no-cache, max-age=0',
                'Pragma' => 'no-cache',
                'User-Agent' => 'Shopware-AppUrlVerifier/' . $this->shopwareVersion,
            ],
        ];
    }

    private function buildVerificationUrl(): string
    {
        $trimmed = rtrim($this->appUrl, '/');

        if (!filter_var($trimmed, \FILTER_VALIDATE_URL)) {
            throw AppException::invalidAppUrl('Invalid URL format.');
        }

        $parts = parse_url($trimmed);
        if (!isset($parts['scheme'], $parts['host'])) {
            throw AppException::invalidAppUrl('Invalid URL format.');
        }

        return $trimmed . self::VERIFY_PATH;
    }

    private function isAnsweredByAnOlderShopwareVersion(?int $statusCode, ?string $body): bool
    {
        return match ($statusCode) {
            // 6.7.9.0 to 6.7.17.x: the verify endpoint answers an unknown token with 400 and an empty body
            Response::HTTP_BAD_REQUEST => $body === '[]',
            // before 6.7.9.0: the verify endpoint does not exist
            Response::HTTP_NOT_FOUND => $body !== null && str_contains($body, '"detail":"No route found for '),
            default => false,
        };
    }
}
