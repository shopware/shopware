<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Increment;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Increment\AbstractIncrementer;
use Shopware\Core\Framework\Increment\ArrayIncrementer;
use Shopware\Core\Framework\Increment\IncrementerGatewayCompilerPass;
use Shopware\Core\Framework\Increment\IncrementException;
use Shopware\Core\Framework\Increment\MySQLIncrementer;
use Shopware\Core\Framework\Increment\RedisIncrementer;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(IncrementerGatewayCompilerPass::class)]
class IncrementerGatewayCompilerPassTest extends TestCase
{
    public function testProcess(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('shopware.increment', [
            'user_activity' => [
                'type' => 'mysql',
            ],
            'message_queue' => [
                'type' => 'redis',
                'config' => ['connection' => 'redis_incrementer'],
            ],
            'another_pool' => [
                'type' => 'array',
            ],
        ]);

        $container->register('shopware.increment.gateway.array', ArrayIncrementer::class)
            ->addArgument('');

        $container->register('shopware.increment.gateway.mysql', MySQLIncrementer::class)
            ->addArgument('')
            ->addArgument(static::createStub(Connection::class));

        $entityCompilerPass = new IncrementerGatewayCompilerPass();
        $entityCompilerPass->process($container);

        // user_activity pool is registered
        static::assertTrue($container->hasDefinition('shopware.increment.user_activity.gateway.mysql'));
        $definition = $container->getDefinition('shopware.increment.user_activity.gateway.mysql');
        static::assertSame(MySQLIncrementer::class, $definition->getClass());
        static::assertTrue($definition->hasTag('shopware.increment.gateway'));

        // message_queue pool is registered
        static::assertTrue($container->hasDefinition('shopware.increment.message_queue.redis_adapter'));
        static::assertTrue($container->hasDefinition('shopware.increment.message_queue.gateway.redis'));
        $definition = $container->getDefinition('shopware.increment.message_queue.gateway.redis');
        static::assertSame(RedisIncrementer::class, $definition->getClass());
        static::assertTrue($definition->hasTag('shopware.increment.gateway'));

        // another_pool is registered
        static::assertTrue($container->hasDefinition('shopware.increment.another_pool.gateway.array'));
        $definition = $container->getDefinition('shopware.increment.another_pool.gateway.array');
        static::assertSame(ArrayIncrementer::class, $definition->getClass());
        static::assertTrue($definition->hasTag('shopware.increment.gateway'));
    }

    public function testCustomPoolGateway(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('shopware.increment', ['custom_pool' => ['type' => 'custom_type']]);

        $customGateway = new class extends AbstractIncrementer {
            public function decrement(string $cluster, string $key): void
            {
            }

            public function increment(string $cluster, string $key): void
            {
            }

            /**
             * @return array<string, array<string, mixed>>
             */
            public function list(string $cluster, int $limit = 5, int $offset = 0): array
            {
                return [];
            }

            public function reset(string $cluster, ?string $key = null): void
            {
            }

            public function getPool(): string
            {
                return 'custom-pool';
            }
        };

        $container->setDefinition('shopware.increment.custom_pool.gateway.custom_type', new Definition($customGateway::class));

        $entityCompilerPass = new IncrementerGatewayCompilerPass();
        $entityCompilerPass->process($container);

        // custom_pool pool is registered
        static::assertTrue($container->hasDefinition('shopware.increment.custom_pool.gateway.custom_type'));
        $definition = $container->getDefinition('shopware.increment.custom_pool.gateway.custom_type');
        static::assertSame($customGateway::class, $definition->getClass());
        static::assertTrue($definition->hasTag('shopware.increment.gateway'));
    }

    public function testInvalidCustomPoolGateway(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('shopware.increment', ['custom_pool' => ['type' => 'custom_type']]);

        $customGateway = new class {
            public function getPool(): string
            {
                return 'custom-pool';
            }
        };

        $container->setDefinition('shopware.increment.custom_pool.gateway.custom_type', new Definition($customGateway::class));

        $entityCompilerPass = new IncrementerGatewayCompilerPass();

        static::expectExceptionObject(
            IncrementException::wrongGatewayClass('shopware.increment.custom_pool.gateway.custom_type', AbstractIncrementer::class)
        );

        $entityCompilerPass->process($container);
    }

    public function testInvalidType(): void
    {
        $this->expectExceptionObject(new \RuntimeException('Can not find increment gateway for configured type foo of pool custom_pool, expected service id shopware.increment.custom_pool.gateway.foo can not be found'));
        $container = new ContainerBuilder();
        $container->setParameter('shopware.increment', ['custom_pool' => [
            'type' => 'foo',
        ]]);
        $container->setParameter('shopware.increment.custom_pool.type', 'invalid');

        $entityCompilerPass = new IncrementerGatewayCompilerPass();
        $entityCompilerPass->process($container);
    }

    public function testInvalidAdapterClass(): void
    {
        $this->expectExceptionObject(new \RuntimeException('Increment gateway with id shopware.increment.custom_pool.gateway.array, expected service instance of Shopware\Core\Framework\Increment\AbstractIncrementer'));
        $container = new ContainerBuilder();
        $container->setParameter('shopware.increment', ['custom_pool' => ['type' => 'array']]);
        $container->setParameter('shopware.increment.custom_pool.type', 'custom_type');
        $container->setDefinition('shopware.increment.gateway.array', new Definition(\ArrayObject::class));

        $entityCompilerPass = new IncrementerGatewayCompilerPass();
        $entityCompilerPass->process($container);
    }

    /**
     * @param array<string, mixed> $poolConfig
     */
    #[DataProvider('redisPoolWithoutConnectionProvider')]
    public function testRedisPoolWithoutConnectionThrows(array $poolConfig): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('shopware.increment', ['custom_pool' => $poolConfig]);

        $entityCompilerPass = new IncrementerGatewayCompilerPass();

        $this->expectExceptionObject(IncrementException::redisConnectionNotConfigured('custom_pool'));

        $entityCompilerPass->process($container);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function redisPoolWithoutConnectionProvider(): iterable
    {
        yield 'no config at all' => [['type' => 'redis']];
        yield 'empty config' => [['type' => 'redis', 'config' => []]];
        yield 'removed url key instead of connection' => [['type' => 'redis', 'config' => ['url' => 'redis://localhost']]];
    }
}
