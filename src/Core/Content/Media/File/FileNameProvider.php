<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\File;

use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Feature;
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

        $possibleFileName = $this->getPossibleFileName($relatedMedia, $preferredFileName);

        if (!str_starts_with($possibleFileName, $preferredFileName)) {
            $exception = MediaException::invalidGeneratedFileName(static::class, $possibleFileName, $preferredFileName);

            // @deprecated tag:v6.8.0 - Remove the feature check and the fallback, always throw the exception
            if (!Feature::isActive('v6.8.0.0')) {
                Feature::triggerDeprecationOrThrow('v6.8.0.0', $exception->getMessage() . ' Other names will throw in v6.8.0.0.');

                $relatedMedia = $this->findOtherMedia(
                    new ContainsFilter('fileName', $preferredFileName),
                    $fileExtension,
                    $mediaId,
                    $context
                );

                return $this->getPossibleFileName($relatedMedia, $preferredFileName);
            }

            throw $exception;
        }

        return $possibleFileName;
    }

    /**
     * The returned name must start with $originalFileName. Other names are deprecated and throw from v6.8.0 on.
     */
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
