<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\VideoCaption;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;

/**
 * @extends Collection<VideoCaption>
 */
#[Package('discovery')]
final class VideoCaptionCollection extends Collection
{
    /**
     * Reads the captions stored under `video.captions` in the meta data of a video and skips malformed entries.
     *
     * @param array<string, mixed>|null $metaData
     */
    public static function fromMetaData(?array $metaData): self
    {
        $collection = new self();

        $video = $metaData['video'] ?? null;
        $captions = \is_array($video) ? ($video['captions'] ?? null) : null;

        if (!\is_array($captions)) {
            return $collection;
        }

        foreach ($captions as $caption) {
            if (!\is_array($caption)) {
                continue;
            }

            $mediaId = $caption['mediaId'] ?? null;
            $language = $caption['language'] ?? null;
            $label = $caption['label'] ?? null;

            if (!\is_string($mediaId) || !\is_string($language)) {
                continue;
            }

            $collection->add(new VideoCaption(
                mediaId: $mediaId,
                language: $language,
                label: \is_string($label) && $label !== '' ? $label : null,
                default: ($caption['default'] ?? false) === true,
            ));
        }

        return $collection;
    }

    /**
     * Writes the captions back into the meta data of a video and removes the key when there are none left.
     *
     * @param array<string, mixed>|null $metaData
     *
     * @return array<string, mixed>|null
     */
    public function applyToMetaData(?array $metaData): ?array
    {
        $metaData ??= [];
        $video = \is_array($metaData['video'] ?? null) ? $metaData['video'] : [];

        if ($this->elements === []) {
            unset($video['captions']);
        } else {
            $video['captions'] = array_values(array_map(
                static fn (VideoCaption $caption): array => [
                    'mediaId' => $caption->mediaId,
                    'language' => $caption->language,
                    'label' => $caption->label,
                    'default' => $caption->default,
                ],
                $this->elements,
            ));
        }

        if ($video === []) {
            unset($metaData['video']);
        } else {
            $metaData['video'] = $video;
        }

        return $metaData === [] ? null : $metaData;
    }

    /**
     * Keeps the first caption marked as default, or falls back to the first caption, so players get exactly one.
     */
    public function ensureSingleDefault(): void
    {
        $default = null;

        foreach ($this->elements as $caption) {
            if ($caption->default && $default === null) {
                $default = $caption;

                continue;
            }

            $caption->default = false;
        }

        $default ??= $this->first();

        if ($default !== null) {
            $default->default = true;
        }
    }

    /**
     * @param list<string> $mediaIds
     */
    public function withoutMedia(array $mediaIds): self
    {
        return $this->filter(
            static fn (VideoCaption $caption): bool => !\in_array($caption->mediaId, $mediaIds, true)
        );
    }

    /**
     * @return list<string>
     */
    public function getMediaIds(): array
    {
        return array_values(array_map(static fn (VideoCaption $caption): string => $caption->mediaId, $this->elements));
    }

    public function getApiAlias(): string
    {
        return 'media_video_caption_collection';
    }

    protected function getExpectedClass(): string
    {
        return VideoCaption::class;
    }
}
