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
    public function testSortsByWidthDescendingAndPreservesKeysAndUrls(): void
    {
        $small = $this->createThumbnailEntity('z-small', 200, 200);
        $large = $this->createThumbnailEntity('a-large', 1600, 900);
        $medium = $this->createThumbnailEntity('medium', 800, 600);
        $collection = new MediaThumbnailCollection([$small, $medium, $large]);

        static::assertSame($collection, $collection->sortByWidthDescending());
        static::assertSame([
            'a-large' => $large,
            'medium' => $medium,
            'z-small' => $small,
        ], $collection->getElements());
        static::assertSame([
            'a-large' => 'https://example.test/a-large.jpg',
            'medium' => 'https://example.test/medium.jpg',
            'z-small' => 'https://example.test/z-small.jpg',
        ], $collection->map(static fn (MediaThumbnailEntity $thumbnail): string => $thumbnail->getUrl()));
    }

    public function testSortsByWidthAscendingAndPreservesKeys(): void
    {
        $large = $this->createThumbnailEntity('large', 1600, 900);
        $small = $this->createThumbnailEntity('small', 200, 200);
        $medium = $this->createThumbnailEntity('medium', 800, 600);
        $collection = new MediaThumbnailCollection([$large, $small, $medium]);

        static::assertSame($collection, $collection->sortByWidth());
        static::assertSame([
            'small' => $small,
            'medium' => $medium,
            'large' => $large,
        ], $collection->getElements());
    }

    public function testKeepsInsertionOrderForEqualWidths(): void
    {
        $first = $this->createThumbnailEntity('first', 800, 600);
        $second = $this->createThumbnailEntity('second', 800, 400);
        $smaller = $this->createThumbnailEntity('smaller', 200, 100);
        $collection = new MediaThumbnailCollection([$first, $smaller, $second]);

        $collection->sortByWidth();

        static::assertSame([
            'smaller' => $smaller,
            'first' => $first,
            'second' => $second,
        ], $collection->getElements());
    }

    public function testSortsEmptyAndSingleCollections(): void
    {
        $empty = new MediaThumbnailCollection();
        static::assertSame($empty, $empty->sortByWidthDescending());
        static::assertSame([], $empty->getElements());
        $thumbnail = $this->createThumbnailEntity('single', 800, 600);
        $single = new MediaThumbnailCollection([$thumbnail]);

        static::assertSame($single, $single->sortByWidthDescending());
        static::assertSame(['single' => $thumbnail], $single->getElements());
        static::assertSame('media_thumbnail_collection', $single->getApiAlias());
    }

    private function createThumbnailEntity(string $id, int $width, int $height): MediaThumbnailEntity
    {
        $thumbnail = new MediaThumbnailEntity();
        $thumbnail->setId($id);
        $thumbnail->setWidth($width);
        $thumbnail->setHeight($height);
        $thumbnail->setUrl('https://example.test/' . $id . '.jpg');

        return $thumbnail;
    }
}
