<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Service;

use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\VideoCaption\SrtToWebVttConverter;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

#[Package('discovery')]
class VideoCaptionFileConverter
{
    private const SOURCE_FILE_EXTENSION = 'srt';

    private const MAX_FILE_SIZE = 5 * 1024 * 1024;

    /**
     * @internal
     *
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(
        private readonly EntityRepository $mediaRepository,
        private readonly MediaService $mediaService,
        private readonly FileNameProvider $fileNameProvider,
        private readonly SrtToWebVttConverter $converter,
    ) {
    }

    /**
     * Stores a WebVTT copy of a SubRip caption file next to it and returns the id of the new media.
     * The SubRip file stays untouched.
     */
    public function convertToWebVtt(string $mediaId, Context $context): string
    {
        $source = $this->mediaRepository->search(new Criteria([$mediaId]), $context)->getEntities()->get($mediaId);

        if ($source === null) {
            throw MediaException::mediaNotFound($mediaId);
        }

        if (mb_strtolower((string) $source->getFileExtension()) !== self::SOURCE_FILE_EXTENSION) {
            throw MediaException::mediaFileTypeNotSupported($mediaId, self::SOURCE_FILE_EXTENSION);
        }

        if (!$source->hasFile()) {
            throw MediaException::missingFile($mediaId);
        }

        if ($source->getFileSize() > self::MAX_FILE_SIZE) {
            throw MediaException::fileSizeLimitExceeded();
        }

        $webVtt = $this->converter->convert($this->mediaService->loadFile($mediaId, $context));

        $targetId = Uuid::randomHex();

        $this->mediaRepository->create([
            [
                'id' => $targetId,
                'mediaFolderId' => $source->getMediaFolderId(),
                'private' => $source->isPrivate(),
            ],
        ], $context);

        $fileName = $this->fileNameProvider->provide((string) $source->getFileName(), 'vtt', $targetId, $context);

        $this->mediaService->saveFile(
            $webVtt,
            'vtt',
            'text/vtt',
            $fileName,
            $context,
            mediaId: $targetId,
            private: $source->isPrivate(),
        );

        return $targetId;
    }
}
