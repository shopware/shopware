<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media\Core\Application;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Content\Media\Core\Application\AbstractMediaUrlGenerator;
use Shopware\Core\Content\Media\Core\Application\RemoteThumbnailLoader;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;

/**
 * @internal
 */
#[Package('discovery')]
class RemoteThumbnailLoaderTest extends TestCase
{
    use IntegrationTestBehaviour;

    public function testStoredThumbnailsAreLoadedFromTheDatabase(): void
    {
        $ids = new IdsCollection();
        $connection = static::getContainer()->get(Connection::class);

        $inserts = new MultiInsertQueryQueue($connection);
        foreach ([201, 401, 801] as $size) {
            $inserts->addInsert('media_thumbnail_size', [
                'id' => $ids->getBytes('size-' . $size),
                'width' => $size,
                'height' => $size,
                'created_at' => '2000-01-01 00:00:00.000',
            ]);
        }
        $inserts->addInsert('media', [
            'id' => $ids->getBytes('media'),
            'path' => 'https://images.example.com/product.jpg',
            'private' => 0,
            'created_at' => '2000-01-01 00:00:00.000',
        ]);
        $inserts->addInsert('media_thumbnail', [
            'id' => $ids->getBytes('thumbnail-800'),
            'media_id' => $ids->getBytes('media'),
            'media_thumbnail_size_id' => $ids->getBytes('size-801'),
            'width' => 801,
            'height' => 801,
            'path' => 'https://images.example.com/product_800.jpg',
            'created_at' => '2000-01-01 00:00:00.000',
        ]);
        $inserts->addInsert('media_thumbnail', [
            'id' => $ids->getBytes('thumbnail-400'),
            'media_id' => $ids->getBytes('media'),
            'media_thumbnail_size_id' => $ids->getBytes('size-401'),
            'width' => 401,
            'height' => 401,
            'path' => 'https://images.example.com/product_400.jpg',
            'created_at' => '2000-01-01 00:00:00.000',
        ]);
        $inserts->addInsert('media_thumbnail', [
            'id' => $ids->getBytes('thumbnail-without-path'),
            'media_id' => $ids->getBytes('media'),
            'media_thumbnail_size_id' => $ids->getBytes('size-201'),
            'width' => 201,
            'height' => 201,
            'created_at' => '2000-01-01 00:00:00.000',
        ]);
        $inserts->execute();

        $loader = new RemoteThumbnailLoader(
            static::getContainer()->get(AbstractMediaUrlGenerator::class),
            $connection,
            static::getContainer()->get('shopware.filesystem.public'),
            static::getContainer()->get(ExtensionDispatcher::class),
            new StaticSystemConfigService([RemoteThumbnailLoader::CONFIG_PREFER_STORED_THUMBNAILS => true]),
            '{mediaUrl}/{mediaPath}?width={width}'
        );

        $media = (new PartialEntity())->assign([
            'id' => $ids->get('media'),
            'path' => 'https://images.example.com/product.jpg',
            'private' => false,
        ]);

        $loader->load([$media]);

        $thumbnails = $media->get('thumbnails');
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        static::assertSame(
            [
                'https://images.example.com/product_400.jpg?ts=946684800',
                'https://images.example.com/product_800.jpg?ts=946684800',
            ],
            array_values($thumbnails->map(static fn (MediaThumbnailEntity $thumbnail): string => $thumbnail->getUrl()))
        );
    }
}
