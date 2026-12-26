<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Filesystem;

use League\Flysystem\Filesystem as LeagueFilesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToGeneratePublicUrl;
use League\Flysystem\Visibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Filesystem\Adapter\AdapterFactoryInterface;
use Shopware\Core\Framework\Adapter\Filesystem\Adapter\LocalFactory;
use Shopware\Core\Framework\Adapter\Filesystem\FilesystemFactory;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(FilesystemFactory::class)]
class FilesystemFactoryTest extends TestCase
{
    public function testMultipleSame(): void
    {
        static::expectExceptionObject(AdapterException::duplicateFilesystemFactory('local'));
        new FilesystemFactory([new LocalFactory(), new LocalFactory()]);
    }

    public function testCreateLocalAdapter(): void
    {
        $factory = new FilesystemFactory([new LocalFactory()]);
        $adapter = $factory->factory([
            'type' => 'local',
            'visibility' => Visibility::PUBLIC,
            'config' => [
                'root' => __DIR__,
            ],
        ]);

        static::assertSame(Visibility::PUBLIC, $adapter->visibility(''));
    }

    public function testCreateLocalAdapterIgnoresThemeVersionStrategyConfiguration(): void
    {
        $factory = new FilesystemFactory([new LocalFactory()]);
        $adapter = $factory->factory([
            'type' => 'local',
            'visibility' => Visibility::PUBLIC,
            'config' => [
                'root' => __DIR__,
            ],
            'use_last_modified_version_strategy' => false,
        ]);

        static::assertSame(Visibility::PUBLIC, $adapter->visibility(''));
    }

    public function testPublicUrlFollowsTheCurrentRequestWithoutConfiguredUrl(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://first.example'));

        $filesystem = (new FilesystemFactory([new LocalFactory()], $requestStack))->factory([
            'type' => 'local',
            'config' => ['root' => __DIR__],
        ]);

        static::assertSame('https://first.example/media/a.jpg', $filesystem->publicUrl('media/a.jpg'));

        $requestStack->pop();
        $requestStack->push(Request::create('https://second.example'));

        static::assertSame('https://second.example/media/a.jpg', $filesystem->publicUrl('media/a.jpg'));
    }

    public function testLocalFactoryOverrideCanReturnACustomFilesystem(): void
    {
        $filesystem = new LeagueFilesystem(new InMemoryFilesystemAdapter());
        $localFactory = new class($filesystem) extends LocalFactory {
            public function __construct(private readonly FilesystemOperator $filesystem)
            {
            }

            public function createFilesystem(array $config, array $filesystemOptions): FilesystemOperator
            {
                return $this->filesystem;
            }
        };

        $actual = (new FilesystemFactory([$localFactory]))->factory([
            'type' => 'local',
            'config' => ['root' => __DIR__],
        ]);

        static::assertSame($filesystem, $actual);
    }

    public function testLocalFactoryOverrideCanUseTheFallbackUrlForItsOwnOperator(): void
    {
        $localFactory = new class extends LocalFactory {
            public function createFilesystem(array $config, array $filesystemOptions): FilesystemOperator
            {
                return new LeagueFilesystem(new InMemoryFilesystemAdapter(), $filesystemOptions);
            }
        };
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://first.example'));
        $filesystem = (new FilesystemFactory([$localFactory], $requestStack))->factory([
            'type' => 'local',
            'config' => ['root' => __DIR__],
        ]);

        static::assertSame('https://first.example/media/a.jpg', $filesystem->publicUrl('media/a.jpg'));
    }

    public function testLocalFactoryOverrideCanConfigureAPublicUrl(): void
    {
        $localFactory = new class extends LocalFactory {
            public function createFilesystem(array $config, array $filesystemOptions): FilesystemOperator
            {
                $filesystemOptions['public_url'] = 'https://plugin.example';

                return parent::createFilesystem($config, $filesystemOptions);
            }
        };
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://first.example'));
        $filesystem = (new FilesystemFactory([$localFactory], $requestStack))->factory([
            'type' => 'local',
            'config' => ['root' => __DIR__],
        ]);

        $requestStack->pop();
        $requestStack->push(Request::create('https://second.example'));

        static::assertSame('https://plugin.example/media/a.jpg', $filesystem->publicUrl('media/a.jpg'));
    }

    public function testPublicUrlKeepsTheConfiguredUrl(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://first.example'));

        $filesystem = (new FilesystemFactory([new LocalFactory()], $requestStack))->factory([
            'type' => 'local',
            'url' => 'https://cdn.example',
            'config' => ['root' => __DIR__],
        ]);

        $requestStack->pop();
        $requestStack->push(Request::create('https://second.example'));

        static::assertSame('https://cdn.example/media/a.jpg', $filesystem->publicUrl('media/a.jpg'));
    }

    public function testPublicUrlFollowsTheCurrentRequestForAdapterFactories(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://first.example'));

        $filesystem = (new FilesystemFactory([new InMemoryAdapterFactory()], $requestStack))->factory([
            'type' => 'memory',
        ]);

        $requestStack->pop();
        $requestStack->push(Request::create('https://second.example'));

        static::assertInstanceOf(LeagueFilesystem::class, $filesystem);
        static::assertSame('https://second.example/media/a.jpg', $filesystem->publicUrl('media/a.jpg'));
    }

    public function testPrivateFilesystemHasNoPublicUrl(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://first.example'));

        $filesystem = (new FilesystemFactory([new LocalFactory()], $requestStack))->privateFactory([
            'type' => 'local',
            'config' => ['root' => __DIR__],
        ]);

        $this->expectException(UnableToGeneratePublicUrl::class);
        $filesystem->publicUrl('media/a.jpg');
    }

    public function testCreateUnknown(): void
    {
        $factory = new FilesystemFactory([new LocalFactory()]);
        static::expectExceptionObject(AdapterException::filesystemFactoryNotFound('test2'));
        $factory->factory([
            'type' => 'test2',
        ]);
    }
}

/**
 * @internal
 */
class InMemoryAdapterFactory implements AdapterFactoryInterface
{
    public function create(array $config): FilesystemAdapter
    {
        return new InMemoryFilesystemAdapter();
    }

    public function getType(): string
    {
        return 'memory';
    }
}
