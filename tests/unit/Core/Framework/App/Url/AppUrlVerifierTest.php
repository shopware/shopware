<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Url;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Exception\AppUrlFailedVerificationException;
use Shopware\Core\Framework\App\Url\AppUrlVerificationTokenStorage;
use Shopware\Core\Framework\App\Url\AppUrlVerifier;
use Shopware\Core\Framework\App\Url\VerificationState;
use Shopware\Core\Framework\App\Url\VerificationStatus;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppUrlVerifier::class)]
class AppUrlVerifierTest extends TestCase
{
    public function testVerifyReturnsTrueInDevMode(): void
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $http = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $lockFactory = new LockFactory(new InMemoryStore());

        $verifier = new AppUrlVerifier('dev', '6.7.1.0', $cache, $http, $lockFactory, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        static::assertTrue($verifier->verify());
    }

    public function testVerifyReturnsTrueIfLockCannotBeAcquired(): void
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $http = new MockHttpClient(new MockResponse('', ['http_code' => 204]));

        $lock = static::createStub(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);

        $lockFactory = static::createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $lockFactory, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        static::assertTrue($verifier->verify());
    }

    public function testVerifyReturnsTrueIfCreateLockThrowsException(): void
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $http = new MockHttpClient(new MockResponse('', ['http_code' => 204]));

        $lock = static::createStub(SharedLockInterface::class);
        $lock->method('acquire')
            ->willThrowException(new LockConflictedException('cannot acquire'));

        $lockFactory = static::createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $lockFactory, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        static::assertTrue($verifier->verify());
    }

    #[DataProvider('verifyOutcomeProvider')]
    public function testVerifyOutcomes(
        MockResponse|callable $responseFactory,
        string $url,
        bool $expectedResult,
        VerificationStatus $expectedStatus,
        ?string $expectedInfo,
        ?int $expectedStatusCode,
    ): void {
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $locks = new LockFactory(new InMemoryStore());

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, new MockHttpClient($responseFactory), $locks, static::createStub(LoggerInterface::class), $clock, appUrl: $url, appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();

        static::assertSame($expectedResult, $result);
        self::assertState(['status' => $expectedStatus, 'info' => $expectedInfo], $state);
        static::assertSame($expectedStatusCode, $state?->statusCode);
    }

    /**
     * @return iterable<string, array{MockResponse|callable, string, bool, VerificationStatus, string|null, int|null}>
     */
    public static function verifyOutcomeProvider(): iterable
    {
        yield '204 > PASS' => [
            new MockResponse('', ['http_code' => 204]),
            'https://example.com',
            true,
            VerificationStatus::PASS,
            null,
            204,
        ];

        yield 'http 204 > PASS' => [
            new MockResponse('', ['http_code' => 204]),
            'http://example.com',
            true,
            VerificationStatus::PASS,
            null,
            204,
        ];

        yield '500 > SOFT_FAIL' => [
            new MockResponse('internal error', ['http_code' => 500]),
            'https://example.com',
            true,
            VerificationStatus::SOFT_FAIL,
            'Unexpected response from APP_URL verification endpoint: HTTP code: "500" body: "internal error"',
            500,
        ];

        yield 'TransportException > SOFT_FAIL' => [
            fn (): never => throw new TransportException('network down'),
            'https://example.com',
            true,
            VerificationStatus::SOFT_FAIL,
            'Failed to connect to APP_URL: network down',
            null,
        ];

        yield 'Generic exception > HARD_FAIL' => [
            fn (): never => throw new \RuntimeException('boom'),
            'https://example.com',
            false,
            VerificationStatus::HARD_FAIL,
            'boom',
            null,
        ];

        yield '429 > SOFT_FAIL' => [
            new MockResponse('too many requests', ['http_code' => 429]),
            'https://example.com',
            true,
            VerificationStatus::SOFT_FAIL,
            'Unexpected response from APP_URL verification endpoint: HTTP code: "429" body: "too many requests"',
            429,
        ];

        yield '404 > HARD_FAIL' => [
            new MockResponse('not found', ['http_code' => 404]),
            'https://example.com',
            false,
            VerificationStatus::HARD_FAIL,
            'Unexpected response from APP_URL verification endpoint: HTTP code: "404" body: "not found"',
            404,
        ];

        yield 'invalid URL > HARD_FAIL' => [
            new MockResponse('', ['http_code' => 204]),
            'not-a-url',
            false,
            VerificationStatus::HARD_FAIL,
            'APP_URL is invalid: Invalid URL format.',
            null,
        ];

        yield '200 (non-204) > HARD_FAIL' => [
            new MockResponse('ok', ['http_code' => 200]),
            'https://example.com',
            false,
            VerificationStatus::HARD_FAIL,
            'Unexpected response from APP_URL verification endpoint: HTTP code: "200" body: "ok"',
            200,
        ];

        yield '302 > HARD_FAIL' => [
            new MockResponse('', ['http_code' => 302]),
            'https://example.com',
            false,
            VerificationStatus::HARD_FAIL,
            'Unexpected response from APP_URL verification endpoint: HTTP code: "302" body: ""',
            302,
        ];
    }

    /**
     * @param list<int> $httpResponseCodes
     * @param list<array{sleep: int, status: VerificationStatus, tries: int, httpCalls: int, return: bool}> $steps
     */
    #[DataProvider('backoffScenarioProvider')]
    public function testBackoffAndRetryScenario(array $httpResponseCodes, array $steps, VerificationStatus $expectedFinal): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2025-01-01T00:00:00Z'));
        $cache = new ArrayAdapter(clock: $clock);
        $locks = new LockFactory(new InMemoryStore());

        $http = new MockHttpClient(
            array_map(
                fn (int $code): MockResponse => new MockResponse($code === 204 ? '' : 'server error', ['http_code' => $code]),
                $httpResponseCodes
            )
        );

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $locks, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        foreach ($steps as $step) {
            if ($step['sleep'] > 0) {
                $clock->sleep($step['sleep']);
            }

            $result = $verifier->verify();
            $state = $verifier->getCurrentState();

            $this->assertStep($state, $step, $result, $http->getRequestsCount());
        }

        $finalState = $verifier->getCurrentState();
        static::assertNotNull($finalState);
        static::assertSame($expectedFinal, $finalState->status);
        if ($expectedFinal === VerificationStatus::HARD_FAIL) {
            $item = $cache->getItem(AppUrlVerifier::VERIFICATION_RESULT_CACHE_KEY);
            static::assertTrue($item->isHit());

            $clock->sleep(60 * 60 * 24); // sleep 24 hours and check again, hard fail should not expire
            $item2 = $cache->getItem(AppUrlVerifier::VERIFICATION_RESULT_CACHE_KEY);
            static::assertTrue($item2->isHit());
        }
    }

    /**
     * @return iterable<string, array{0: list<int>, 1: list<array{sleep: int, status: VerificationStatus, tries: int, httpCalls: int, return: bool}>, 2: VerificationStatus}>
     */
    public static function backoffScenarioProvider(): iterable
    {
        yield '500 > 500 > 500 (soft fail retries with exponential backoff)' => [
            [500, 500, 500],
            [
                self::step(0, VerificationStatus::SOFT_FAIL, 1, 1, true),  // first attempt
                self::step(60 - 1, VerificationStatus::SOFT_FAIL, 1, 1, true), // inside backoff1 (no retry)
                self::step(1, VerificationStatus::SOFT_FAIL, 2, 2, true), // on boundary1 (second attempt)
                self::step(120 - 1, VerificationStatus::SOFT_FAIL, 2, 2, true), // inside backoff2 (no retry)
                self::step(1, VerificationStatus::SOFT_FAIL, 3, 3, true), // on boundary2 (third attempt)
            ],
            VerificationStatus::SOFT_FAIL,
        ];
        yield '500 > 500 > 204 (soft fail is converted to pass on retry)' => [
            [500, 500, 204],
            [
                self::step(0, VerificationStatus::SOFT_FAIL, 1, 1, true), // first attempt
                self::step(60 - 1, VerificationStatus::SOFT_FAIL, 1, 1, true), // inside backoff1 (no retry)
                self::step(1, VerificationStatus::SOFT_FAIL, 2, 2, true), // on boundary1 (second attempt)
                self::step(120 - 1, VerificationStatus::SOFT_FAIL, 2, 2, true), // inside backoff2 (no retry)
                self::step(1, VerificationStatus::PASS, 3, 3, true), // on boundary2 (final attempt)
            ],
            VerificationStatus::PASS,
        ];
    }

    public function testNoRetryInsideFirstBackoffWindow(): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2025-01-01T00:00:00Z'));
        $cache = new ArrayAdapter();
        $locks = new LockFactory(new InMemoryStore());

        $http = new MockHttpClient(new MockResponse('server error', ['http_code' => 500]));

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $locks, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();

        static::assertTrue($result);
        self::assertState(['status' => VerificationStatus::SOFT_FAIL, 'tries' => 1], $state);

        $clock->sleep(60 - 1);
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();
        static::assertTrue($result);
        self::assertState(['status' => VerificationStatus::SOFT_FAIL, 'tries' => 1], $state);
    }

    public function testRetryIsPerformedExactlyAtFirstBoundary(): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2025-01-01T00:00:00Z'));
        $cache = new ArrayAdapter();
        $locks = new LockFactory(new InMemoryStore());

        $http = new MockHttpClient([
            new MockResponse('server error', ['http_code' => 500]),
            new MockResponse('server error', ['http_code' => 500]),
        ]);

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $locks, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        $verifier->verify();
        static::assertSame(1, $http->getRequestsCount());

        $clock->sleep(60);
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();

        static::assertTrue($result);
        static::assertSame(2, $http->getRequestsCount());
        self::assertState(['status' => VerificationStatus::SOFT_FAIL, 'tries' => 2], $state);
    }

    public function testPassOnRetryAfterSoftFail(): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2025-01-01T00:00:00Z'));
        $cache = new ArrayAdapter();
        $locks = new LockFactory(new InMemoryStore());

        $http = new MockHttpClient([
            new MockResponse('server error', ['http_code' => 500]),
            new MockResponse('', ['http_code' => 204]),
        ]);

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $locks, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();
        static::assertTrue($result);
        self::assertState(['status' => VerificationStatus::SOFT_FAIL], $state);

        $clock->sleep(60);
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();

        static::assertTrue($result);
        self::assertState(['status' => VerificationStatus::PASS, 'tries' => 2], $state);
    }

    public function testSoftFailBackoffIsCappedAtOneHour(): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2025-01-01T00:00:00Z'));
        $cache = new ArrayAdapter();
        $locks = new LockFactory(new InMemoryStore());

        $existingState = new VerificationState(
            'https://example.com',
            VerificationStatus::SOFT_FAIL,
            10,
            $clock->now(),
            'server error',
            statusCode: null,
        );

        $item = $cache->getItem(AppUrlVerifier::VERIFICATION_RESULT_CACHE_KEY);
        $item->set($existingState);
        $item->expiresAfter(60 * 60 * 24);
        $cache->save($item);

        $http = new MockHttpClient(new MockResponse('server error', ['http_code' => 500]));
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $locks, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();
        static::assertTrue($result);
        self::assertState(['status' => VerificationStatus::SOFT_FAIL, 'tries' => 10], $state);
        static::assertSame(0, $http->getRequestsCount());

        $clock->sleep(60 * 60 - 1);
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();
        static::assertTrue($result);
        self::assertState(['status' => VerificationStatus::SOFT_FAIL, 'tries' => 10], $state);
        static::assertSame(0, $http->getRequestsCount());

        $clock->sleep(1);
        $result = $verifier->verify();
        $state = $verifier->getCurrentState();
        static::assertTrue($result);
        self::assertState(['status' => VerificationStatus::SOFT_FAIL, 'tries' => 11], $state);
        static::assertSame(1, $http->getRequestsCount());
    }

    public function testVerifyNowClearsOldStateAndRecomputes(): void
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $locks = new LockFactory(new InMemoryStore());

        $state = new VerificationState(
            'https://example.com',
            VerificationStatus::SOFT_FAIL,
            2,
            $clock->now(),
            'some error',
            statusCode: null,
        );

        $item = $cache->getItem(AppUrlVerifier::VERIFICATION_RESULT_CACHE_KEY);
        $item->set($state);
        $item->expiresAfter(60 * 60 * 24);
        $cache->save($item);

        $http = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $locks, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        $state = $verifier->getCurrentState();
        self::assertState(['status' => VerificationStatus::SOFT_FAIL, 'tries' => 2], $state);

        $clock->sleep(2);

        $result = $verifier->forceVerify();
        self::assertState(['status' => VerificationStatus::PASS, 'tries' => 1, 'at' => $clock->now()], $result);
        static::assertEquals($result, $verifier->getCurrentState());
    }

    public function testVerifyNowRunsInNonProdEnvironments(): void
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $locks = new LockFactory(new InMemoryStore());

        $http = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $verifier = new AppUrlVerifier('dev', '6.7.1.0', $cache, $http, $locks, static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        $result = $verifier->forceVerify();
        self::assertState(['status' => VerificationStatus::PASS, 'tries' => 1, 'at' => $clock->now()], $result);
        static::assertSame(1, $http->getRequestsCount());
    }

    public function testVerifyNowRecordsASoftFailIfTheLockCannotBeAcquired(): void
    {
        $lock = static::createStub(SharedLockInterface::class);
        $lock->method('acquire')->willThrowException(new LockAcquiringException('store unavailable'));

        $lockFactory = static::createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $cache = new ArrayAdapter();
        $cache->save($cache->getItem(AppUrlVerifier::VERIFICATION_RESULT_CACHE_KEY)->set(
            new VerificationState('https://example.com', VerificationStatus::PASS, 1, new \DateTimeImmutable(), info: null, statusCode: null)
        ));

        $http = new MockHttpClient();
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $lockFactory, static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        $state = $verifier->forceVerify();

        self::assertState(['status' => VerificationStatus::SOFT_FAIL, 'info' => 'Could not acquire the verification lock: store unavailable'], $state);
        static::assertEquals($state, $verifier->getCurrentState());
        static::assertSame(0, $http->getRequestsCount());
    }

    public function testVerifyNowIgnoresLockReleaseFailures(): void
    {
        $lock = static::createStub(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->method('release')->willThrowException(new LockReleasingException('store unavailable'));

        $lockFactory = static::createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $http = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), $http, $lockFactory, static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        $state = $verifier->forceVerify();

        self::assertState(['status' => VerificationStatus::PASS], $state);
    }

    public function testVerifyNowReusesAPass(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), $http, new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        $first = $verifier->forceVerify();
        $second = $verifier->forceVerify();

        self::assertState(['status' => VerificationStatus::PASS], $second);
        static::assertSame($first, $second);
        static::assertSame(1, $http->getRequestsCount());
    }

    public function testVerifyNowRetriesAfterAFailure(): void
    {
        $http = new MockHttpClient([
            new MockResponse('not found', ['http_code' => 404]),
            new MockResponse('', ['http_code' => 204]),
        ]);
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), $http, new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        self::assertState(['status' => VerificationStatus::HARD_FAIL], $verifier->forceVerify());
        self::assertState(['status' => VerificationStatus::PASS], $verifier->forceVerify());
        static::assertSame(2, $http->getRequestsCount());
    }

    public function testVerifyNowVerifiesAgainAfterReset(): void
    {
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('not found', ['http_code' => 404]),
        ]);
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), $http, new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));
        self::assertState(['status' => VerificationStatus::PASS], $verifier->forceVerify());

        $verifier->reset();

        self::assertState(['status' => VerificationStatus::HARD_FAIL], $verifier->forceVerify());
        static::assertSame(2, $http->getRequestsCount());
    }

    public function testTheAdministrationCheckReportsAFailedVerification(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['http_code' => 404]));

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), $http, new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        static::assertFalse($verifier->verifyForAdministration());
    }

    public function testTheAdministrationCheckIsSkippedWhenTheAppUrlCheckIsDisabled(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['http_code' => 404]));

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), $http, new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: true, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        static::assertTrue($verifier->verifyForAdministration());
        static::assertSame(0, $http->getRequestsCount());
    }

    public function testGetCurrentStateReturnsNullWhenCacheEmpty(): void
    {
        $cache = new ArrayAdapter();
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, new MockHttpClient(), new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        static::assertNull($verifier->getCurrentState());
    }

    public function testGetCurrentState(): void
    {
        $cache = new ArrayAdapter();
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, new MockHttpClient(), new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        $state = new VerificationState(
            'https://example.com',
            VerificationStatus::SOFT_FAIL,
            2,
            new \DateTimeImmutable('@1234567890'),
            'server busy',
            statusCode: null,
        );

        $item = $cache->getItem(AppUrlVerifier::VERIFICATION_RESULT_CACHE_KEY);
        $item->set($state);
        $cache->save($item);

        static::assertEquals($state, $verifier->getCurrentState());
    }

    #[DataProvider('completeVerificationProvider')]
    public function testCompleteVerification(?string $storedToken, string $token, bool $expectedResult): void
    {
        $tokenStorage = static::createStub(AppUrlVerificationTokenStorage::class);
        $tokenStorage->method('get')->willReturn($storedToken);
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), new MockHttpClient(), new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: $tokenStorage);

        $result = $verifier->completeVerification('randomid', $token);

        static::assertSame($expectedResult, $result);
    }

    public static function completeVerificationProvider(): \Generator
    {
        yield 'no-stored-token' => [
            null,
            bin2hex(random_bytes(16)),
            false,
        ];

        yield 'invalid-stored-token' => [
            bin2hex(random_bytes(14)),
            bin2hex(random_bytes(16)),
            false,
        ];

        yield 'invalid-user-token' => [
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(14)),
            false,
        ];

        yield 'both-tokens-invalid' => [
            bin2hex(random_bytes(14)),
            bin2hex(random_bytes(14)),
            false,
        ];

        $token = bin2hex(random_bytes(16));

        yield 'success-tokens-match' => [
            $token,
            $token,
            true,
        ];
    }

    public function testTheRegistrationCheckFailsWhenAnotherShopAnswersAppUrl(): void
    {
        $clock = new MockClock();
        $http = new MockHttpClient(new MockResponse('', ['http_code' => 409]));
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), $http, new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        $this->expectExceptionObject(AppException::appUrlFailedVerification(new VerificationState('https://example.com', VerificationStatus::HARD_FAIL, 1, $clock->now(), 'Unexpected response from APP_URL verification endpoint: HTTP code: "409" body: ""', 409)));

        $verifier->verifyForRegistration();
    }

    #[DataProvider('answersThatDoNotFailTheRegistrationCheck')]
    public function testTheRegistrationCheckPassesWhenAppUrlCouldStillBeThisShop(MockResponse|callable $response): void
    {
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), new MockHttpClient($response), new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        $verifier->verifyForRegistration();

        static::assertNull($verifier->getCurrentState());
    }

    /**
     * @return iterable<string, array{MockResponse|callable}>
     */
    public static function answersThatDoNotFailTheRegistrationCheck(): iterable
    {
        yield 'the shop answers APP_URL' => [new MockResponse('', ['http_code' => 204])];
        yield 'a release without the verify endpoint answers APP_URL' => [new MockResponse('{"errors":[{"code":"0","status":"404","title":"Not Found","detail":"No route found for \u0022GET https:\/\/example.com\/api\/app-system\/shop\/verify\u0022"}]}', ['http_code' => 404])];
        yield 'a release that answers an unknown token with 400 answers APP_URL' => [new MockResponse('[]', ['http_code' => 400])];
        yield 'a proxy cannot reach the shop' => [new MockResponse('bad gateway', ['http_code' => 502])];
        yield 'APP_URL is unreachable' => [fn (): never => throw new TransportException('network down')];
    }

    #[DataProvider('answersThatFailTheRegistrationCheck')]
    public function testTheRegistrationCheckFailsWhenAppUrlCannotBeThisShop(MockResponse $response): void
    {
        $verifier = new AppUrlVerifier('prod', '6.7.1.0', new ArrayAdapter(), new MockHttpClient($response), new LockFactory(new InMemoryStore()), static::createStub(LoggerInterface::class), new MockClock(), appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        $this->expectException(AppUrlFailedVerificationException::class);

        $verifier->verifyForRegistration();
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function answersThatFailTheRegistrationCheck(): iterable
    {
        yield 'a server that is not Shopware answers APP_URL' => [new MockResponse('<html>Not Found</html>', ['http_code' => 404])];
        yield 'a server that is not Shopware rejects the request' => [new MockResponse('bad request', ['http_code' => 400])];
        yield 'a firewall blocks APP_URL' => [new MockResponse('blocked', ['http_code' => 403])];
        yield 'APP_URL redirects' => [new MockResponse('', ['http_code' => 302])];
    }

    public function testLogsOnHardFail(): void
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $locks = new LockFactory(new InMemoryStore());
        $http = new MockHttpClient(new MockResponse('not found', ['http_code' => 404]));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with(
                'App URL verification failed with status: "HARD_FAIL"',
                ['info' => 'Unexpected response from APP_URL verification endpoint: HTTP code: "404" body: "not found"', 'numTries' => 1]
            );

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $locks, $logger, $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        $result = $verifier->verify();
        static::assertFalse($result);
    }

    public function testLogsOnSoftFail(): void
    {
        $cache = new ArrayAdapter();
        $clock = new MockClock();
        $locks = new LockFactory(new InMemoryStore());
        $http = new MockHttpClient(new MockResponse('server error', ['http_code' => 500]));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('info')
            ->with(
                'App URL verification failed with status: "SOFT_FAIL"',
                ['info' => 'Unexpected response from APP_URL verification endpoint: HTTP code: "500" body: "server error"', 'numTries' => 1]
            );

        $verifier = new AppUrlVerifier('prod', '6.7.1.0', $cache, $http, $locks, $logger, $clock, appUrl: 'https://example.com', appUrlCheckDisabled: false, tokenStorage: static::createStub(AppUrlVerificationTokenStorage::class));

        $result = $verifier->verify();
        static::assertTrue($result);
    }

    /**
     * @return array{sleep: int, status: VerificationStatus, tries: int, httpCalls: int, return: bool}
     */
    private static function step(
        int $sleep,
        VerificationStatus $expectedStatus,
        int $expectedNumTries,
        int $expectedNumHttpCalls,
        bool $expectedReturn
    ): array {
        return [
            'sleep' => $sleep,
            'status' => $expectedStatus,
            'tries' => $expectedNumTries,
            'httpCalls' => $expectedNumHttpCalls,
            'return' => $expectedReturn,
        ];
    }

    /**
     * @param array{sleep: int, status: VerificationStatus, tries: int, httpCalls: int, return: bool} $step
     */
    private function assertStep(?VerificationState $state, array $step, bool $return, int $numHttpCalls): void
    {
        self::assertState(
            [
                'status' => $step['status'],
                'tries' => $step['tries'],
            ],
            $state,
        );

        static::assertSame($step['return'], $return);
        static::assertSame($step['httpCalls'], $numHttpCalls);
    }

    /**
     * @param array{status: VerificationStatus, tries?: int, at?: \DateTimeImmutable, info?: string|null} $expectedState
     */
    private static function assertState(array $expectedState, ?VerificationState $state): void
    {
        static::assertNotNull($state);
        static::assertSame($state->status, $expectedState['status']);

        static::assertSame($expectedState['tries'] ?? 1, $state->numTries);

        if (isset($expectedState['at'])) {
            static::assertSame($expectedState['at']->getTimestamp(), $state->at->getTimestamp());
        }

        if (isset($expectedState['info'])) {
            static::assertSame($expectedState['info'], $state->info);
        }
    }
}
