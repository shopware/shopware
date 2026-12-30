<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Product;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Feature\FeatureException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexAliasSwitchedEvent;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexingFinishedEvent;
use Shopware\Elasticsearch\Product\ElasticsearchOptimizeSwitch;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ElasticsearchOptimizeSwitch::class)]
#[DisabledFeatures(['v6.8.0.0'])]
class ElasticsearchOptimizeSwitchTest extends TestCase
{
    public function testNoSubscribersInMajorMode(): void
    {
        Feature::withFeatureEnabled('v6.8.0.0', static function (): void {
            static::assertSame([], ElasticsearchOptimizeSwitch::getSubscribedEvents());
        });
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the major feature flag.
     */
    public function testDirectInvocationThrowsInMajorMode(): void
    {
        $subscriber = $this->createSubscriber(new ArrayKeyValueStorage([]), static::createStub(Connection::class));
        $this->expectException(FeatureException::class);

        Feature::withFeatureEnabled('v6.8.0.0', static fn () => $subscriber->onIndexingFinished(new ElasticsearchIndexingFinishedEvent()));
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the major feature flag.
     */
    public function testAliasSwitchInvocationThrowsInMajorMode(): void
    {
        $subscriber = $this->createSubscriber(new ArrayKeyValueStorage([]), static::createStub(Connection::class));
        $this->expectException(FeatureException::class);

        Feature::withFeatureEnabled('v6.8.0.0', static fn () => $subscriber->onAliasSwitched(new ElasticsearchIndexAliasSwitchedEvent(['sw_product_1' => 'sw_product'])));
    }

    public function testGetSubscribers(): void
    {
        static::assertSame([
            ElasticsearchIndexingFinishedEvent::class => 'onIndexingFinished',
            ElasticsearchIndexAliasSwitchedEvent::class => 'onAliasSwitched',
        ], ElasticsearchOptimizeSwitch::getSubscribedEvents());
    }

    public function testOnIndexingFinishedSetsFlagWhenNoProductAliasSwitchIsPending(): void
    {
        $storage = new ArrayKeyValueStorage([]);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchOne')
            ->with(static::stringContains('elasticsearch_index_task'), ['entity' => 'product'])
            ->willReturn(false);

        $this->createSubscriber($storage, $connection)->onIndexingFinished(new ElasticsearchIndexingFinishedEvent());

        static::assertTrue($storage->get(ElasticsearchOptimizeSwitch::FLAG));
    }

    public function testOnIndexingFinishedLeavesFlagUnsetWhileProductAliasSwitchIsPending(): void
    {
        $storage = new ArrayKeyValueStorage([]);
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('1');

        $this->createSubscriber($storage, $connection)->onIndexingFinished(new ElasticsearchIndexingFinishedEvent());

        static::assertFalse($storage->has(ElasticsearchOptimizeSwitch::FLAG));
    }

    public function testOnAliasSwitchedSetsFlagWhenProductAliasSwitched(): void
    {
        $storage = new ArrayKeyValueStorage([]);

        $this->createSubscriber($storage, static::createStub(Connection::class))->onAliasSwitched(new ElasticsearchIndexAliasSwitchedEvent([
            'sw_category_1' => 'sw_category',
            'sw_product_1' => 'sw_product',
        ]));

        static::assertTrue($storage->get(ElasticsearchOptimizeSwitch::FLAG));
    }

    /**
     * @param array<string, string> $changes
     */
    #[DataProvider('otherAliasChangesProvider')]
    public function testOnAliasSwitchedLeavesFlagUnsetWithoutProductAlias(array $changes): void
    {
        $storage = new ArrayKeyValueStorage([]);

        $this->createSubscriber($storage, static::createStub(Connection::class))->onAliasSwitched(new ElasticsearchIndexAliasSwitchedEvent($changes));

        static::assertFalse($storage->has(ElasticsearchOptimizeSwitch::FLAG));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function otherAliasChangesProvider(): iterable
    {
        yield 'no changes' => [[]];
        yield 'other alias' => [['sw_category_1' => 'sw_category']];
    }

    private function createSubscriber(ArrayKeyValueStorage $storage, Connection $connection): ElasticsearchOptimizeSwitch
    {
        $helper = static::createStub(ElasticsearchHelper::class);
        $helper->method('getIndexName')->willReturnCallback(static fn (EntityDefinition $definition): string => 'sw_' . $definition->getEntityName());

        return new ElasticsearchOptimizeSwitch($storage, $connection, $helper, new ProductDefinition());
    }
}
