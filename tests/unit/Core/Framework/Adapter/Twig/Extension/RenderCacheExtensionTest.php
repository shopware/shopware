<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig\Extension;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\Extension\RenderCacheExtension;
use Shopware\Core\Framework\Log\Package;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RenderCacheExtension::class)]
class RenderCacheExtensionTest extends TestCase
{
    public function testMemoizeCachesWithinSingleScopeAndClearsAfterwards(): void
    {
        $extension = new RenderCacheExtension();
        $calls = 0;
        $compute = static function () use (&$calls): string {
            ++$calls;

            return 'call-' . $calls;
        };

        $firstScope = $extension->scope(static fn (): array => [
            $extension->memoize('key', $compute),
            $extension->memoize('key', $compute),
        ]);
        $secondScope = $extension->scope(static fn (): array => [
            $extension->memoize('key', $compute),
            $extension->memoize('key', $compute),
        ]);

        static::assertSame(['call-1', 'call-1'], $firstScope);
        static::assertSame(['call-2', 'call-2'], $secondScope);
        static::assertSame(2, $calls);
    }

    public function testMemoizeCachesNullValues(): void
    {
        $extension = new RenderCacheExtension();
        $calls = 0;
        $compute = static function () use (&$calls): ?string {
            ++$calls;

            return null;
        };

        $results = $extension->scope(static fn (): array => [
            $extension->memoize('nullable', $compute),
            $extension->memoize('nullable', $compute),
        ]);

        static::assertSame([null, null], $results);
        static::assertSame(1, $calls);
    }

    public function testScopeIsolatesNestedScopes(): void
    {
        $extension = new RenderCacheExtension();
        $calls = 0;
        $compute = static function () use (&$calls): string {
            ++$calls;

            return 'call-' . $calls;
        };

        $results = $extension->scope(static function () use ($extension, $compute): array {
            $outerBefore = $extension->memoize('key', $compute);
            $inner = $extension->scope(static fn (): array => [
                $extension->memoize('key', $compute),
                $extension->memoize('key', $compute),
            ]);
            $outerAfter = $extension->memoize('key', $compute);

            return [$outerBefore, $inner, $outerAfter];
        });

        static::assertSame(['call-1', ['call-2', 'call-2'], 'call-1'], $results);
        static::assertSame(2, $calls);
    }

    public function testScopePopsFrameWhenCallbackThrows(): void
    {
        $extension = new RenderCacheExtension();
        $calls = 0;
        $compute = static function () use (&$calls): string {
            ++$calls;

            return 'call-' . $calls;
        };
        $exception = new \RuntimeException('boom');

        try {
            $extension->scope(static function () use ($extension, $compute, $exception): never {
                $extension->memoize('key', $compute);

                throw $exception;
            });
        } catch (\RuntimeException $caught) {
            static::assertSame($exception, $caught);
        }

        static::assertSame('call-2', $extension->memoize('key', $compute), 'Frame must be popped after an exception');
        static::assertSame(2, $calls);
    }

    public function testMemoizeComputesWithoutCachingOutsideScope(): void
    {
        $extension = new RenderCacheExtension();
        $calls = 0;
        $compute = static function () use (&$calls): string {
            ++$calls;

            return 'call-' . $calls;
        };

        static::assertSame('call-1', $extension->memoize('key', $compute));
        static::assertSame('call-2', $extension->memoize('key', $compute));
        static::assertSame(2, $calls);
    }

    public function testResetClearsActiveFrames(): void
    {
        $extension = new RenderCacheExtension();
        $calls = 0;
        $compute = static function () use (&$calls): string {
            ++$calls;

            return 'call-' . $calls;
        };

        $results = $extension->scope(static function () use ($extension, $compute): array {
            $beforeReset = $extension->memoize('key', $compute);
            $extension->reset();
            $afterReset = $extension->memoize('key', $compute);

            return [$beforeReset, $afterReset];
        });

        static::assertSame(['call-1', 'call-2'], $results);
        static::assertSame(2, $calls);
    }

    public function testMemoizeOnUsesRegisteredExtensionAndFallsBackWithoutIt(): void
    {
        $calls = 0;
        $compute = static function () use (&$calls): string {
            ++$calls;

            return 'call-' . $calls;
        };

        $plainTwig = new Environment(new ArrayLoader());
        static::assertSame('call-1', RenderCacheExtension::memoizeOn($plainTwig, 'key', $compute));
        static::assertSame('call-2', RenderCacheExtension::memoizeOn($plainTwig, 'key', $compute));

        $extension = new RenderCacheExtension();
        $twigWithCache = new Environment(new ArrayLoader());
        $twigWithCache->addExtension($extension);

        $scoped = $extension->scope(static fn (): array => [
            RenderCacheExtension::memoizeOn($twigWithCache, 'key', $compute),
            RenderCacheExtension::memoizeOn($twigWithCache, 'key', $compute),
        ]);

        static::assertSame(['call-3', 'call-3'], $scoped);
        static::assertSame(3, $calls);
    }
}
