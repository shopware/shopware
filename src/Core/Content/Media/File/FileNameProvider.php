<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\File;

use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Log\Package;

#[Package('discovery')]
abstract class FileNameProvider
{
    /**
     * @internal
     *
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(private readonly EntityRepository $mediaRepository)
    {
    }

    public function provide(
        string $preferredFileName,
        string $fileExtension,
        ?string $mediaId,
        Context $context
    ): string {
        $fileName = $this->getNextFileName($preferredFileName, new MediaCollection(), 0);

        $mediaWithFileName = $this->findOtherMedia(
            new EqualsFilter('fileName', $fileName),
            $fileExtension,
            $mediaId,
            $context
        );

        if (!$this->isTaken($fileName, $mediaWithFileName)) {
            return $fileName;
        }

        $relatedMedia = $this->findOtherMedia(
            new PrefixFilter('fileName', $preferredFileName),
            $fileExtension,
            $mediaId,
            $context
        );

        return $this->getPossibleFileName($relatedMedia, $preferredFileName);
    }

    // Names must start with $originalFileName, and iteration 0 receives no related media.
    abstract protected function getNextFileName(
        string $originalFileName,
        MediaCollection $relatedMedia,
        int $iteration
    ): string;

    private function findOtherMedia(
        Filter $fileNameFilter,
        string $fileExtension,
        ?string $mediaId,
        Context $context
    ): MediaCollection {
        $criteria = new Criteria();
        $criteria->addFilter(new MultiFilter(
            MultiFilter::CONNECTION_AND,
            [
                $fileNameFilter,
                new EqualsFilter('fileExtension', $fileExtension),
                new NotEqualsFilter('id', $mediaId),
            ]
        ));

        return $this->mediaRepository->search($criteria, $context)->getEntities();
    }

    private function getPossibleFileName(
        MediaCollection $relatedMedia,
        string $preferredFileName,
        int $iteration = 0
    ): string {
        $nextFileName = $this->getNextFileName($preferredFileName, $relatedMedia, $iteration);

        if ($this->isTaken($nextFileName, $relatedMedia)) {
            return $this->getPossibleFileName($relatedMedia, $preferredFileName, $iteration + 1);
        }

        return $nextFileName;
    }

    private function isTaken(string $fileName, MediaCollection $media): bool
    {
        foreach ($media as $entity) {
            if ($entity->hasFile() && $entity->getFileName() === $fileName) {
                return true;
            }
        }

        return false;
    }
}
