<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Kernel\HttpCacheKernel;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;
use Symfony\Component\HttpKernel\HttpCache\SurrogateInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HttpCacheKernel::class)]
class HttpCacheKernelTest extends TestCase
{
    #[TestDox('Returns the store it was built with')]
    public function testReturnsTheStoreItWasBuiltWith(): void
    {
        $store = static::createStub(StoreInterface::class);

        static::assertSame($store, $this->createKernel($store)->getStore());
    }

    #[TestDox('Releases its store when it is no longer used')]
    public function testReleasesItsStoreWhenItIsNoLongerUsed(): void
    {
        $store = static::createStub(StoreInterface::class);
        $reference = \WeakReference::create($store);

        $kernel = $this->createKernel($store);
        unset($kernel, $store);

        static::assertNull($reference->get(), 'the shutdown function of the HTTP cache must not keep the store alive');
    }

    private function createKernel(StoreInterface $store): HttpCacheKernel
    {
        return new HttpCacheKernel(
            static::createStub(HttpKernelInterface::class),
            $store,
            static::createStub(SurrogateInterface::class),
            [],
            static::createStub(EventDispatcherInterface::class),
            false,
        );
    }
}
