<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Test\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\Cache\ResetSafeArrayAdapter;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ResetSafeArrayAdapter::class)]
class ResetSafeArrayAdapterTest extends TestCase
{
    public function testResetKeepsCachedItems(): void
    {
        $adapter = new ResetSafeArrayAdapter('test_namespace');

        $item = $adapter->getItem('foo');
        $item->set('bar');
        $adapter->save($item);

        $adapter->reset();

        $cached = $adapter->getItem('foo');
        static::assertTrue($cached->isHit(), 'Items must survive kernel service resets');
        static::assertSame('bar', $cached->get());
    }

    public function testClearRemovesCachedItems(): void
    {
        $adapter = new ResetSafeArrayAdapter('test_namespace');

        $item = $adapter->getItem('foo');
        $item->set('bar');
        $adapter->save($item);

        $adapter->clear();

        static::assertFalse($adapter->getItem('foo')->isHit(), 'Explicit clear() must remove all items');
    }
}
