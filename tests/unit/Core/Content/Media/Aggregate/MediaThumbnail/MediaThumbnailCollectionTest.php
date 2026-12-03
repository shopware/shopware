<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Aggregate\MediaThumbnail;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MediaThumbnailCollection::class)]
class MediaThumbnailCollectionTest extends TestCase
{
    public function testSortsByWidthDescendingAndPreservesTiesKeysAndUrls(): void
    {
        $small = $this->thumbnail('z-small', 200, 200);
        $large = $this->thumbnail('a-large', 1600, 900);
        $firstTie = $this->thumbnail('z-medium', 800, 600);
        $secondTie = $this->thumbnail('a-medium', 800, 800);
        $collection = new MediaThumbnailCollection([$small, $firstTie, $large, $secondTie]);

        static::assertSame($collection, $collection->sortByWidthDescending());
        static::assertSame([
            'a-large' => $large,
            'z-medium' => $firstTie,
            'a-medium' => $secondTie,
            'z-small' => $small,
        ], $collection->getElements());
        static::assertSame([
            'a-large' => 'https://example.test/a-large.jpg',
            'z-medium' => 'https://example.test/z-medium.jpg',
            'a-medium' => 'https://example.test/a-medium.jpg',
            'z-small' => 'https://example.test/z-small.jpg',
        ], $collection->map(static fn (MediaThumbnailEntity $thumbnail): string => $thumbnail->getUrl()));
    }

    public function testEmptyAndSingleCollectionsDoNotRequireInitializedWidths(): void
    {
        $empty = new MediaThumbnailCollection();
        static::assertSame($empty, $empty->sortByWidthDescending());
        static::assertSame([], $empty->getElements());
        $thumbnail = new MediaThumbnailEntity();
        $thumbnail->setId('single');
        $single = new MediaThumbnailCollection([$thumbnail]);

        static::assertSame($single, $single->sortByWidthDescending());
        static::assertSame(['single' => $thumbnail], $single->getElements());
        static::assertSame('media_thumbnail_collection', $single->getApiAlias());
    }

    private function thumbnail(string $id, int $width, int $height): MediaThumbnailEntity
    {
        $thumbnail = new MediaThumbnailEntity();
        $thumbnail->setId($id);
        $thumbnail->setWidth($width);
        $thumbnail->setHeight($height);
        $thumbnail->setUrl('https://example.test/' . $id . '.jpg');

        return $thumbnail;
    }
}
