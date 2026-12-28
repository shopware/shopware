<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\RateLimiter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimiterException;
use Shopware\Core\Framework\RateLimiter\RateLimiterFactory;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\RateLimiter\Policy\FixedWindowLimiter;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RateLimiter::class)]
class RateLimiterTest extends TestCase
{
    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
    }

    public function testExceptionIsThrownForUnknownRoute(): void
    {
        static::expectExceptionObject(RateLimiterException::factoryNotFound('some-route'));
        $rateLimiter = new RateLimiter();
        $rateLimiter->ensureAccepted('some-route', 'some-key');
    }

    public function testExceptionIsThrownWhenLimitExceeded(): void
    {
        $limiter = new FixedWindowLimiter('test', 1, new \DateInterval('PT1M'), new InMemoryStorage());

        $factory = static::createStub(RateLimiterFactory::class);
        $factory->method('create')->willReturn($limiter);

        $rateLimiter = new RateLimiter();
        $rateLimiter->registerLimiterFactory('some-route', $factory);
        $rateLimiter->ensureAccepted('some-route', 'some-key');

        // The wait time in the message is computed from the clock; freeze it so both exceptions read the same second.
        Clock::set(new MockClock());

        static::expectExceptionObject(RateLimiterException::limitExceeded($limiter->consume(0)->getRetryAfter()->getTimestamp()));

        $rateLimiter->ensureAccepted('some-route', 'some-key');
    }

    public function testEnsureAcceptedPassesSalesChannelIdToFactory(): void
    {
        $limiter = new FixedWindowLimiter('test', 10, new \DateInterval('PT1M'), new InMemoryStorage());

        $factory = $this->createMock(RateLimiterFactory::class);
        $factory
            ->expects($this->once())
            ->method('create')
            ->with('some-key', 'sales-channel-id')
            ->willReturn($limiter);

        $rateLimiter = new RateLimiter();
        $rateLimiter->registerLimiterFactory('some-route', $factory);
        $rateLimiter->ensureAccepted('some-route', 'some-key', 'sales-channel-id');
    }

    #[DoesNotPerformAssertions]
    public function testEnsureAcceptedIfConfiguredSkipsWhenNotConfigured(): void
    {
        $rateLimiter = new RateLimiter();
        $rateLimiter->ensureAcceptedIfConfigured('non-existent-route', 'some-key');
    }

    public function testEnsureAcceptedIfConfiguredEnforcesWhenConfigured(): void
    {
        $limiter = new FixedWindowLimiter('test', 1, new \DateInterval('PT1M'), new InMemoryStorage());

        $factory = $this->createMock(RateLimiterFactory::class);
        $factory->expects($this->exactly(2))->method('create')->with('some-key')->willReturn($limiter);

        $rateLimiter = new RateLimiter();
        $rateLimiter->registerLimiterFactory('some-route', $factory);
        $rateLimiter->ensureAcceptedIfConfigured('some-route', 'some-key');

        static::expectExceptionObject(RateLimiterException::limitExceeded($limiter->consume(0)->getRetryAfter()->getTimestamp()));

        $rateLimiter->ensureAcceptedIfConfigured('some-route', 'some-key');
    }

    #[DoesNotPerformAssertions]
    public function testResetIfConfiguredSkipsWhenNotConfigured(): void
    {
        $rateLimiter = new RateLimiter();
        $rateLimiter->resetIfConfigured('non-existent-route', 'some-key');
    }

    public function testResetIfConfiguredResetsWhenConfigured(): void
    {
        $limiter = new FixedWindowLimiter('test', 1, new \DateInterval('PT1M'), new InMemoryStorage());

        $factory = $this->createMock(RateLimiterFactory::class);
        $factory->expects($this->exactly(3))->method('create')->with('some-key')->willReturn($limiter);

        $rateLimiter = new RateLimiter();
        $rateLimiter->registerLimiterFactory('some-route', $factory);
        $rateLimiter->ensureAcceptedIfConfigured('some-route', 'some-key');
        $rateLimiter->resetIfConfigured('some-route', 'some-key');

        // without the reset this would throw RateLimitExceededException
        $rateLimiter->ensureAccepted('some-route', 'some-key');
    }
}
