<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Aggregate\MediaThumbnail;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<MediaThumbnailEntity>
 */
#[Package('discovery')]
class MediaThumbnailCollection extends EntityCollection
{
    public function sortByWidthDescending(): self
    {
        $this->sort(static fn (MediaThumbnailEntity $a, MediaThumbnailEntity $b): int => $b->getWidth() <=> $a->getWidth());

        return $this;
    }

    public function sortByWidth(): self
    {
        $this->sortBy(static fn (MediaThumbnailEntity $thumbnail): int => $thumbnail->getWidth());

        return $this;
    }

    public function getApiAlias(): string
    {
        return 'media_thumbnail_collection';
    }

    protected function getExpectedClass(): string
    {
        return MediaThumbnailEntity::class;
    }
}
