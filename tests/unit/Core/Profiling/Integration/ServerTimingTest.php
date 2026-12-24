<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Profiling\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheHitEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Profiling\Integration\ServerTiming;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ServerTiming::class)]
class ServerTimingTest extends TestCase
{
    public function testAddsStoppedEventToServerTimingHeader(): void
    {
        $serverTiming = new ServerTiming();
        $serverTiming->start('test::event', 'test', []);
        usleep(10000);
        $serverTiming->stop('test::event');

        $response = new Response();
        $serverTiming->onResponseEvent(new ResponseEvent(
            static::createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        static::assertStringStartsWith('test.event;dur=', (string) $response->headers->get('Server-Timing'));
    }

    public function testReportsARepeatedSpanOnceWithItsTotalDuration(): void
    {
        $serverTiming = new ServerTiming();
        $serverTiming->start('cart::process', 'test', []);
        usleep(2000);
        $serverTiming->stop('cart::process');
        $serverTiming->start('cart::process', 'test', []);
        usleep(2000);
        $serverTiming->stop('cart::process');

        $header = $this->dispatchResponseEvent($serverTiming);

        static::assertMatchesRegularExpression('/^cart\.process;dur=(\d+\.\d+)$/', (string) $header);
        static::assertGreaterThanOrEqual(4.0, (float) substr((string) $header, \strlen('cart.process;dur=')));
    }

    public function testCountsTheTimeOfNestedSpansWithTheSameNameOnce(): void
    {
        $serverTiming = new ServerTiming();
        $startedAt = hrtime(true);
        $serverTiming->start('cart::process', 'test', []);
        usleep(20000);
        $serverTiming->start('cart::process', 'test', []);
        usleep(20000);
        $serverTiming->stop('cart::process');
        $serverTiming->stop('cart::process');
        $elapsed = (hrtime(true) - $startedAt) / 1e6;

        $header = $this->dispatchResponseEvent($serverTiming);

        static::assertMatchesRegularExpression('/^cart\.process;dur=(\d+\.\d+)$/', (string) $header);
        $duration = (float) substr((string) $header, \strlen('cart.process;dur='));
        static::assertGreaterThanOrEqual(39.0, $duration);
        static::assertLessThanOrEqual($elapsed + 1.0, $duration);
    }

    public function testSanitisesSpanNamesToHeaderTokens(): void
    {
        $serverTiming = new ServerTiming();
        $serverTiming->start('product:indexer:stock', 'test', []);
        usleep(1000);
        $serverTiming->stop('product:indexer:stock');
        $serverTiming->start('Product Search - Active Products', 'test', []);
        usleep(1000);
        $serverTiming->stop('Product Search - Active Products');

        $header = $this->dispatchResponseEvent($serverTiming);

        static::assertMatchesRegularExpression(
            '/^product-indexer-stock;dur=\d+\.\d+, Product-Search---Active-Products;dur=\d+\.\d+$/',
            (string) $header
        );
    }

    public function testLeavesOutSpansThatAreStillRunning(): void
    {
        $serverTiming = new ServerTiming();
        $serverTiming->start('finished', 'test', []);
        usleep(1000);
        $serverTiming->stop('finished');
        $serverTiming->start('running', 'test', []);
        usleep(1000);

        $header = $this->dispatchResponseEvent($serverTiming);

        static::assertMatchesRegularExpression('/^finished;dur=\d+\.\d+$/', (string) $header);
    }

    public function testMarksHttpCacheHitsWhenTheIntegrationIsActive(): void
    {
        $response = new Response();
        $response->headers->set('Server-Timing', 'stale;dur=12.000000');

        (new ServerTiming(['ServerTiming']))->onHttpCacheHit(
            new HttpCacheHitEvent(static::createStub(CacheItemInterface::class), new Request(), $response)
        );

        static::assertSame('cache;desc=hit', $response->headers->get('Server-Timing'));
    }

    public function testDoesNotMarkHttpCacheHitsWhenTheIntegrationIsInactive(): void
    {
        $response = new Response();

        (new ServerTiming(['Datadog']))->onHttpCacheHit(
            new HttpCacheHitEvent(static::createStub(CacheItemInterface::class), new Request(), $response)
        );

        static::assertFalse($response->headers->has('Server-Timing'));
    }

    private function dispatchResponseEvent(ServerTiming $serverTiming): ?string
    {
        $response = new Response();
        $serverTiming->onResponseEvent(new ResponseEvent(
            static::createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        return $response->headers->get('Server-Timing');
    }
}
