<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Sync;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Sync\SyncBehavior;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SyncBehavior::class)]
class SyncBehaviorTest extends TestCase
{
    public function testDefaultsToNoIndexingBehaviorAndNoWrittenCallback(): void
    {
        $behavior = new SyncBehavior();

        static::assertNull($behavior->getIndexingBehavior());
        static::assertSame([], $behavior->getSkipIndexers());
        static::assertSame([], $behavior->getOnlyIndexers());
        static::assertNull($behavior->getWrittenCallback());
    }

    public function testReturnsTheGivenValues(): void
    {
        $callback = static function (EntityWrittenContainerEvent $event): void {
        };

        $behavior = new SyncBehavior('disable-indexing', ['product.indexer'], ['category.indexer'], $callback);

        static::assertSame('disable-indexing', $behavior->getIndexingBehavior());
        static::assertSame(['product.indexer'], $behavior->getSkipIndexers());
        static::assertSame(['category.indexer'], $behavior->getOnlyIndexers());
        static::assertSame($callback, $behavior->getWrittenCallback());
    }
}
