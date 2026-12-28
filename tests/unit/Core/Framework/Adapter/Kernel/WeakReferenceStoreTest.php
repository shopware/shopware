<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Kernel\WeakReferenceStore;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\StoreInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WeakReferenceStore::class)]
class WeakReferenceStoreTest extends TestCase
{
    #[TestDox('Forwards every call to the store while it exists')]
    public function testForwardsEveryCallToTheStore(): void
    {
        $request = new Request();
        $response = new Response();

        $inner = $this->createMock(StoreInterface::class);
        $inner->expects($this->once())->method('lookup')->with($request)->willReturn($response);
        $inner->expects($this->once())->method('write')->with($request, $response)->willReturn('key');
        $inner->expects($this->once())->method('invalidate')->with($request);
        $inner->expects($this->once())->method('lock')->with($request)->willReturn('path');
        $inner->expects($this->once())->method('unlock')->with($request)->willReturn(true);
        $inner->expects($this->once())->method('isLocked')->with($request)->willReturn(true);
        $inner->expects($this->once())->method('purge')->with('http://localhost/')->willReturn(true);
        $inner->expects($this->once())->method('cleanup');

        $store = new WeakReferenceStore($inner);

        static::assertSame($response, $store->lookup($request));
        static::assertSame('key', $store->write($request, $response));
        $store->invalidate($request);
        static::assertSame('path', $store->lock($request));
        static::assertTrue($store->unlock($request));
        static::assertTrue($store->isLocked($request));
        static::assertTrue($store->purge('http://localhost/'));
        $store->cleanup();
    }

    #[TestDox('Does not keep the store alive and answers like an empty store once it is gone')]
    public function testDoesNotKeepTheStoreAlive(): void
    {
        $inner = static::createStub(StoreInterface::class);
        $reference = \WeakReference::create($inner);

        $store = new WeakReferenceStore($inner);
        unset($inner);

        static::assertNull($reference->get());

        $request = new Request();

        static::assertNull($store->lookup($request));
        static::assertSame('', $store->write($request, new Response()));
        $store->invalidate($request);
        static::assertFalse($store->lock($request));
        static::assertFalse($store->unlock($request));
        static::assertFalse($store->isLocked($request));
        static::assertFalse($store->purge('http://localhost/'));
        $store->cleanup();
    }
}
