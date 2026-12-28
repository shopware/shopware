<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Content\Media\MediaAiOrigin;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Test\Media\MediaFixtures;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;

/**
 * @internal
 */
#[Package('discovery')]
class MediaEntityTest extends TestCase
{
    use IntegrationTestBehaviour;
    use MediaFixtures;

    /**
     * @var EntityRepository<MediaCollection>
     */
    private EntityRepository $repository;

    private Context $context;

    protected function setUp(): void
    {
        $this->repository = static::getContainer()->get('media.repository');
        $this->context = Context::createDefaultContext();
    }

    public function testWriteReadMinimalFields(): void
    {
        $media = $this->getEmptyMedia();

        $criteria = $this->getIdCriteria($media->getId());
        $result = $this->repository->search($criteria, $this->context);
        $media = $result->getEntities()->first();

        static::assertInstanceOf(MediaEntity::class, $media);
        static::assertSame($media->getId(), $media->getId());
    }

    public function testThumbnailsAreConvertedToStructWhenFetchedFromDb(): void
    {
        $this->setFixtureContext($this->context);
        $media = $this->getMediaWithThumbnail();

        $criteria = $this->getIdCriteria($media->getId());
        $searchResult = $this->repository->search($criteria, $this->context);
        $fetchedMedia = $searchResult->getEntities()->get($media->getId());

        static::assertInstanceOf(MediaEntity::class, $fetchedMedia);
        static::assertInstanceOf(MediaThumbnailCollection::class, $fetchedMedia->getThumbnails());

        $persistedThumbnail = $fetchedMedia->getThumbnails()->first();
        static::assertInstanceOf(MediaThumbnailEntity::class, $persistedThumbnail);
        static::assertSame(200, $persistedThumbnail->getWidth());
        static::assertSame(200, $persistedThumbnail->getHeight());
    }

    public function testThumbnailsHaveTheAiOriginOfTheirMedia(): void
    {
        $this->setFixtureContext($this->context);
        $media = $this->getMediaWithThumbnail();

        $this->repository->update([['id' => $media->getId(), 'aiOrigin' => MediaAiOrigin::Generated->value]], $this->context);

        static::assertSame([MediaAiOrigin::Generated], $this->thumbnailAiOrigins($media->getId(), false));
        static::assertSame([MediaAiOrigin::Generated], $this->thumbnailAiOrigins($media->getId(), true));

        $this->repository->update([['id' => $media->getId(), 'aiOrigin' => null]], $this->context);

        static::assertSame([null], $this->thumbnailAiOrigins($media->getId(), false));
        static::assertSame([null], $this->thumbnailAiOrigins($media->getId(), true));
    }

    public function testThumbnailsLoadedOnTheirOwnWithTheirMediaHaveItsAiOrigin(): void
    {
        $this->setFixtureContext($this->context);
        $media = $this->getMediaWithThumbnail();
        $this->repository->update([['id' => $media->getId(), 'aiOrigin' => MediaAiOrigin::Modified->value]], $this->context);

        $criteria = (new Criteria())->addFilter(new EqualsFilter('mediaId', $media->getId()))->addAssociation('media');
        $thumbnails = static::getContainer()->get('media_thumbnail.repository')->search($criteria, $this->context)->getEntities();

        $thumbnail = $thumbnails->first();
        static::assertCount(1, $thumbnails);
        static::assertInstanceOf(MediaThumbnailEntity::class, $thumbnail);
        static::assertSame(MediaAiOrigin::Modified, $thumbnail->getAiOrigin());
    }

    public function testAnUnknownAiOriginIsRejected(): void
    {
        $media = $this->getEmptyMedia();

        $this->expectException(WriteException::class);

        $this->repository->update([['id' => $media->getId(), 'aiOrigin' => 'foo']], $this->context);
    }

    public function testDeleteMediaWithTags(): void
    {
        $media = $this->getEmptyMedia();

        $this->repository->update([
            [
                'id' => $media->getId(),
                'tags' => [['name' => 'test tag']],
            ],
        ], $this->context);

        $this->repository->delete([['id' => $media->getId()]], $this->context);
    }

    private function getIdCriteria(string $mediaId): Criteria
    {
        $criteria = new Criteria();
        $criteria->setOffset(0);
        $criteria->setLimit(1);
        $criteria->addFilter(new EqualsFilter('media.id', $mediaId));

        return $criteria;
    }

    /**
     * @return list<MediaAiOrigin|null>
     */
    private function thumbnailAiOrigins(string $mediaId, bool $withThumbnailAssociation): array
    {
        $criteria = $this->getIdCriteria($mediaId);
        if ($withThumbnailAssociation) {
            $criteria->addAssociation('thumbnails');
        }

        $media = $this->repository->search($criteria, $this->context)->getEntities()->get($mediaId);
        static::assertInstanceOf(MediaEntity::class, $media);

        return array_values($media->getThumbnails()?->map(static fn (MediaThumbnailEntity $thumbnail): ?MediaAiOrigin => $thumbnail->getAiOrigin()) ?? []);
    }
}
