<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheKeyEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\Cache\TwigHmrCacheSubscriber;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The removal of the compiled templates is covered by the integration test, because it needs a real Twig cache directory.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigHmrCacheSubscriber::class)]
class TwigHmrCacheSubscriberTest extends TestCase
{
    private const TWIG_CACHE_DIR = '/var/cache/test/twig';

    public function testGetSubscribedEvents(): void
    {
        static::assertSame(
            [
                HttpCacheKeyEvent::class => 'bypassCache',
                KernelEvents::REQUEST => ['resetTwigCache', 4096],
            ],
            TwigHmrCacheSubscriber::getSubscribedEvents()
        );
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideRequests')]
    public function testBypassCache(bool $debug, array $headers, bool $expectedCacheable): void
    {
        $request = new Request();
        $request->headers->add($headers);
        $event = new HttpCacheKeyEvent($request);

        (new TwigHmrCacheSubscriber($debug, self::TWIG_CACHE_DIR, static::createStub(Filesystem::class)))->bypassCache($event);

        static::assertSame($expectedCacheable, $event->isCacheable);
    }

    /**
     * @return iterable<string, array{bool, array<string, string>, bool}>
     */
    public static function provideRequests(): iterable
    {
        yield 'hot reload request in debug mode' => [true, ['sw-twig-hmr' => '1'], false];
        yield 'regular request in debug mode' => [true, [], true];
        yield 'other header value in debug mode' => [true, ['sw-twig-hmr' => '0'], true];
        yield 'hot reload request without debug mode' => [false, ['sw-twig-hmr' => '1'], true];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideRequestsWithoutReset')]
    public function testResetTwigCacheKeepsTheCache(bool $debug, array $headers, int $requestType): void
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('exists')->willReturn(true);
        $filesystem->expects($this->never())->method('remove');

        $request = new Request();
        $request->headers->add($headers);
        $event = new RequestEvent(static::createStub(HttpKernelInterface::class), $request, $requestType);

        (new TwigHmrCacheSubscriber($debug, self::TWIG_CACHE_DIR, $filesystem))->resetTwigCache($event);
    }

    /**
     * @return iterable<string, array{bool, array<string, string>, int}>
     */
    public static function provideRequestsWithoutReset(): iterable
    {
        yield 'regular request in debug mode' => [true, [], HttpKernelInterface::MAIN_REQUEST];
        yield 'hot reload request without reset in debug mode' => [true, ['sw-twig-hmr' => '1'], HttpKernelInterface::MAIN_REQUEST];
        yield 'reset request without debug mode' => [false, ['sw-twig-hmr-reset' => '1'], HttpKernelInterface::MAIN_REQUEST];
        yield 'reset header on a sub request' => [true, ['sw-twig-hmr-reset' => '1'], HttpKernelInterface::SUB_REQUEST];
    }

    public function testResetTwigCacheWithoutCacheDirectory(): void
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects($this->once())->method('exists')->with(self::TWIG_CACHE_DIR)->willReturn(false);
        $filesystem->expects($this->never())->method('remove');

        $request = new Request();
        $request->headers->set('sw-twig-hmr-reset', '1');
        $event = new RequestEvent(static::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new TwigHmrCacheSubscriber(true, self::TWIG_CACHE_DIR, $filesystem))->resetTwigCache($event);
    }
}
