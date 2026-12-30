<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Service;

use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaType\VideoType;
use Shopware\Core\Content\Media\VideoCaption\VideoCaptionCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Log\Package;

#[Package('discovery')]
class VideoCaptionService
{
    private const CAPTION_FILE_EXTENSION = 'vtt';

    private const CAPTION_MIME_TYPE = 'text/vtt';

    private const MAX_READABLE_FILE_SIZE = 5 * 1024 * 1024;

    /**
     * @internal
     *
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(private readonly EntityRepository $mediaRepository)
    {
    }

    /**
     * Replaces the captions of a video. An empty collection removes all captions.
     */
    public function assignCaptionsToVideo(string $videoMediaId, VideoCaptionCollection $captions, Context $context): void
    {
        $video = $this->mediaRepository->search(new Criteria([$videoMediaId]), $context)->getEntities()->get($videoMediaId);

        if ($video === null) {
            throw MediaException::mediaNotFound($videoMediaId);
        }

        if (!$this->isVideo($video)) {
            throw MediaException::mediaFileTypeNotSupported($videoMediaId, 'video');
        }

        $this->validateUniqueness($captions);
        $this->validateCaptionFiles($video, $captions, $context);

        // Only the write needs the system scope, because the meta data of media is write protected
        $context->scope(Context::SYSTEM_SCOPE, function (Context $scopedContext) use ($video, $captions): void {
            $this->validateNotLinkedElsewhere($video->getId(), $captions, $scopedContext);

            $captions->ensureSingleDefault();

            $this->mediaRepository->update([
                [
                    'id' => $video->getId(),
                    'metaData' => $captions->applyToMetaData($video->getMetaData()),
                ],
            ], $scopedContext);
        });
    }

    /**
     * Makes sure the media is a stored caption file that is small enough to be read into memory.
     */
    public function assertReadableCaptionFile(string $mediaId, Context $context): void
    {
        $file = $this->mediaRepository->search(new Criteria([$mediaId]), $context)->getEntities()->get($mediaId);

        if ($file === null) {
            throw MediaException::mediaNotFound($mediaId);
        }

        if (!$this->isCaptionFile($file)) {
            throw MediaException::mediaFileTypeNotSupported($mediaId, self::CAPTION_FILE_EXTENSION);
        }

        $this->assertStoredAndReadable($file);
    }

    /**
     * Returns the readable caption file that the video shows as captions.
     * Linking a caption file to a video publishes its text, also when the file itself is private.
     */
    public function getLinkedCaptionFile(string $videoMediaId, string $mediaId, Context $context): MediaEntity
    {
        return $context->scope(Context::SYSTEM_SCOPE, function (Context $scopedContext) use ($videoMediaId, $mediaId): MediaEntity {
            $media = $this->mediaRepository->search(new Criteria([$videoMediaId, $mediaId]), $scopedContext)->getEntities();

            $video = $media->get($videoMediaId);
            $file = $media->get($mediaId);

            if ($video === null || $file === null || !$this->isVideo($video)) {
                throw MediaException::mediaNotFound($mediaId);
            }

            if (!\in_array($mediaId, VideoCaptionCollection::fromMetaData($video->getMetaData())->getMediaIds(), true)) {
                throw MediaException::mediaNotFound($mediaId);
            }

            if (!$this->isCaptionFile($file)) {
                throw MediaException::mediaFileTypeNotSupported($mediaId, self::CAPTION_FILE_EXTENSION);
            }

            $this->assertStoredAndReadable($file);

            return $file;
        });
    }

    private function validateUniqueness(VideoCaptionCollection $captions): void
    {
        $mediaIds = [];
        $languages = [];

        foreach ($captions as $caption) {
            if (isset($mediaIds[$caption->mediaId])) {
                throw MediaException::videoCaptionAlreadyLinked($caption->mediaId);
            }

            $language = mb_strtolower($caption->language);
            if (isset($languages[$language])) {
                throw MediaException::duplicateVideoCaptionLanguage($caption->language);
            }

            $mediaIds[$caption->mediaId] = true;
            $languages[$language] = true;
        }
    }

    /**
     * File extension and mime type of media can be changed through the API, so a media entity can pass as a video
     * and as a caption file at once. A video linked as a caption could reference itself or build a cycle.
     *
     * Linking a caption file publishes its text, so a new caption file has to be readable in the scope of the caller.
     * Private product downloads are readable there as well, so outside of the system scope a new caption file also has to be public.
     * Files the video already shows stay linked, also when they are private.
     */
    private function validateCaptionFiles(MediaEntity $video, VideoCaptionCollection $captions, Context $context): void
    {
        $mediaIds = $captions->getMediaIds();
        if ($mediaIds === []) {
            return;
        }

        if (\in_array($video->getId(), $mediaIds, true)) {
            throw MediaException::mediaFileTypeNotSupported($video->getId(), self::CAPTION_FILE_EXTENSION);
        }

        $linkedIds = array_values(array_intersect(
            $mediaIds,
            VideoCaptionCollection::fromMetaData($video->getMetaData())->getMediaIds(),
        ));
        $newIds = array_values(array_diff($mediaIds, $linkedIds));

        $files = new MediaCollection();

        if ($newIds !== []) {
            $files->merge($this->mediaRepository->search(new Criteria($newIds), $context)->getEntities());
        }

        if ($linkedIds !== []) {
            $files->merge($context->scope(
                Context::SYSTEM_SCOPE,
                fn (Context $scopedContext): MediaCollection => $this->mediaRepository->search(new Criteria($linkedIds), $scopedContext)->getEntities(),
            ));
        }

        foreach ($mediaIds as $mediaId) {
            $file = $files->get($mediaId);

            if ($file === null) {
                throw MediaException::mediaNotFound($mediaId);
            }

            if ($file->isPrivate() && $context->getScope() !== Context::SYSTEM_SCOPE && \in_array($mediaId, $newIds, true)) {
                throw MediaException::mediaNotFound($mediaId);
            }

            if (!$this->isCaptionFile($file) || $this->isVideo($file)) {
                throw MediaException::mediaFileTypeNotSupported($mediaId, self::CAPTION_FILE_EXTENSION);
            }

            $this->assertStoredAndReadable($file);
        }
    }

    private function assertStoredAndReadable(MediaEntity $file): void
    {
        if (!$file->hasFile()) {
            throw MediaException::missingFile($file->getId());
        }

        if ($file->getFileSize() > self::MAX_READABLE_FILE_SIZE) {
            throw MediaException::fileSizeLimitExceeded();
        }
    }

    private function validateNotLinkedElsewhere(string $videoMediaId, VideoCaptionCollection $captions, Context $context): void
    {
        $mediaIds = $captions->getMediaIds();
        if ($mediaIds === []) {
            return;
        }

        $criteria = new Criteria();
        $criteria->addFilter(
            new PrefixFilter('mimeType', 'video/'),
            new NotFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('id', $videoMediaId)]),
            new MultiFilter(MultiFilter::CONNECTION_OR, array_map(
                static fn (string $mediaId): ContainsFilter => new ContainsFilter('metaData', $mediaId),
                $mediaIds,
            )),
        );

        foreach ($this->mediaRepository->search($criteria, $context)->getEntities() as $otherVideo) {
            $linked = array_intersect($mediaIds, VideoCaptionCollection::fromMetaData($otherVideo->getMetaData())->getMediaIds());

            if ($linked !== []) {
                throw MediaException::videoCaptionAlreadyLinked(array_values($linked)[0]);
            }
        }
    }

    private function isCaptionFile(MediaEntity $media): bool
    {
        return $media->getFileExtension() === self::CAPTION_FILE_EXTENSION || $media->getMimeType() === self::CAPTION_MIME_TYPE;
    }

    private function isVideo(MediaEntity $media): bool
    {
        if ($media->getMediaType() instanceof VideoType) {
            return true;
        }

        return \is_string($media->getMimeType()) && str_starts_with($media->getMimeType(), 'video/');
    }
}
