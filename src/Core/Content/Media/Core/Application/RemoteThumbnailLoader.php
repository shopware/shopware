<?php
declare(strict_types=1);

namespace Shopware\Core\Content\Media\Core\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Content\Media\Core\Params\UrlParams;
use Shopware\Core\Content\Media\Extension\ResolveRemoteThumbnailUrlExtension;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaType\ImageType;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The remote thumbnail loader is responsible for generating the urls for media entities, and it's thumbnails.
 *
 * @final
 */
#[Package('discovery')]
class RemoteThumbnailLoader implements ResetInterface
{
    final public const CONFIG_PREFER_STORED_THUMBNAILS = 'core.media.preferStoredThumbnails';

    /**
     * @var ?array<string, array<array{media_thumbnail_size_id: string, width: string, height: string}>>
     */
    private ?array $mediaFolderThumbnailSizes = null;

    /**
     * @internal
     *
     * @param list<array{width: int, height: int}> $fallbackThumbnailSizes
     */
    public function __construct(
        private readonly AbstractMediaUrlGenerator $generator,
        private readonly Connection $connection,
        private readonly FilesystemOperator $filesystem,
        private readonly ExtensionDispatcher $extensions,
        private readonly SystemConfigService $systemConfigService,
        private readonly string $pattern = '',
        private readonly array $fallbackThumbnailSizes = []
    ) {
    }

    /**
     * Collects all urls of the media entities and triggers the AbstractMediaUrlGenerator to generate the urls.
     * The generated urls will be assigned to the entities afterward.
     *
     * Generates the thumbnails for the media entities according to the provided pattern and media thumbnail sizes.
     * The generated thumbnails will be assigned to the entities afterward.
     *
     * If `core.media.preferStoredThumbnails` is enabled, media with stored thumbnails get those instead,
     * e.g. thumbnails created via the external thumbnail API.
     *
     * @param iterable<MediaEntity|PartialEntity> $media
     */
    public function load(iterable $media): void
    {
        $mapping = $this->map($media);

        if ($mapping === []) {
            return;
        }

        $urls = $this->generator->generate($mapping);

        $storedThumbnails = $this->systemConfigService->getBool(self::CONFIG_PREFER_STORED_THUMBNAILS)
            ? $this->getStoredThumbnails(\array_keys($mapping))
            : [];

        $mediaThumbnailSizes = $this->getMediaThumbnailSizes();
        $baseUrl = $this->getBaseUrl();

        foreach ($media as $mediaEntity) {
            if (!isset($urls[$mediaEntity->getUniqueIdentifier()])) {
                continue;
            }

            $mediaEntity->assign(['url' => $urls[$mediaEntity->getUniqueIdentifier()]]);

            if (isset($storedThumbnails[$mediaEntity->getUniqueIdentifier()])) {
                $mediaEntity->assign(['thumbnails' => $storedThumbnails[$mediaEntity->getUniqueIdentifier()]]);

                continue;
            }

            $mediaFolderId = $mediaEntity->get('mediaFolderId');
            $thumbnailSizes = $mediaThumbnailSizes[$mediaFolderId] ?? [];

            if ($thumbnailSizes === [] || $this->isVectorGraphic($mediaEntity)) {
                $mediaEntity->assign(['thumbnails' => new MediaThumbnailCollection()]);

                continue;
            }

            $thumbnails = new MediaThumbnailCollection();
            foreach ($thumbnailSizes as $size) {
                $url = $this->getUrl(
                    $mediaEntity,
                    $baseUrl,
                    $size['width'],
                    $size['height']
                );
                if ($url === null) {
                    continue;
                }

                $thumbnail = new MediaThumbnailEntity();
                $thumbnail->assign([
                    'id' => Uuid::randomHex(),
                    'mediaId' => $mediaEntity->getUniqueIdentifier(),
                    'mediaThumbnailSizeId' => $size['media_thumbnail_size_id'],
                    'width' => (int) $size['width'],
                    'height' => (int) $size['height'],
                    'url' => $url,
                ]);

                $thumbnails->add($thumbnail);
            }

            $mediaEntity->assign(['thumbnails' => $thumbnails]);
        }
    }

    public function reset(): void
    {
        $this->mediaFolderThumbnailSizes = null;
    }

    /**
     * @param iterable<Entity> $entities
     *
     * @return array<string, UrlParams>
     */
    private function map(iterable $entities): array
    {
        $mapped = [];

        foreach ($entities as $entity) {
            if (!$entity->has('path') || (string) $entity->get('path') === '') {
                continue;
            }
            // don't generate private urls
            if (!$entity->has('private') || $entity->get('private')) {
                continue;
            }

            $mapped[$entity->getUniqueIdentifier()] = UrlParams::fromMedia($entity);
        }

        return $mapped;
    }

    /**
     * Loads the thumbnails stored in the database for the given media ids, with their urls generated like for local thumbnails.
     * Thumbnails without a path are skipped, as no url can be generated for them.
     *
     * @param list<string> $mediaIds
     *
     * @return array<string, MediaThumbnailCollection>
     */
    private function getStoredThumbnails(array $mediaIds): array
    {
        /** @var list<array{id: string, media_id: string, media_thumbnail_size_id: ?string, width: string, height: string, path: string, created_at: string, updated_at: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT
                LOWER(HEX(id)) AS id,
                LOWER(HEX(media_id)) AS media_id,
                LOWER(HEX(media_thumbnail_size_id)) AS media_thumbnail_size_id,
                width,
                height,
                path,
                created_at,
                updated_at
            FROM media_thumbnail
            WHERE media_id IN (:mediaIds) AND path IS NOT NULL AND path != \'\'
            ORDER BY width, height',
            ['mediaIds' => Uuid::fromHexToBytesList($mediaIds)],
            ['mediaIds' => ArrayParameterType::BINARY]
        );

        if ($rows === []) {
            return [];
        }

        $grouped = [];
        $mapping = [];
        foreach ($rows as $row) {
            $thumbnail = new MediaThumbnailEntity();
            $thumbnail->assign([
                'id' => $row['id'],
                'mediaId' => $row['media_id'],
                'mediaThumbnailSizeId' => $row['media_thumbnail_size_id'],
                'width' => (int) $row['width'],
                'height' => (int) $row['height'],
                'path' => $row['path'],
                'createdAt' => new \DateTimeImmutable($row['created_at']),
                'updatedAt' => $row['updated_at'] !== null ? new \DateTimeImmutable($row['updated_at']) : null,
            ]);

            $grouped[$row['media_id']] ??= new MediaThumbnailCollection();
            $grouped[$row['media_id']]->add($thumbnail);
            $mapping[$row['id']] = UrlParams::fromThumbnail($thumbnail);
        }

        $urls = $this->generator->generate($mapping);

        foreach ($grouped as $thumbnails) {
            foreach ($thumbnails as $thumbnail) {
                $thumbnail->assign(['url' => $urls[$thumbnail->getId()] ?? null]);
            }
        }

        return $grouped;
    }

    /**
     * @return array<string, array<array{media_thumbnail_size_id: string, width: string, height: string}>>
     */
    private function getMediaThumbnailSizes(): array
    {
        if ($this->mediaFolderThumbnailSizes !== null) {
            return $this->mediaFolderThumbnailSizes;
        }

        /** @var list<array{configuration_id: string, media_thumbnail_size_id: string, width: string, height: string}> $sizes */
        $sizes = $this->connection->fetchAllAssociative(
            '
            SELECT
                LOWER(HEX(mfcmts.media_folder_configuration_id)) AS configuration_id,
                LOWER(HEX(mts.id)) AS media_thumbnail_size_id,
                mts.width,
                mts.height
            FROM media_folder_configuration_media_thumbnail_size mfcmts
            INNER JOIN media_thumbnail_size mts ON mfcmts.media_thumbnail_size_id = mts.id'
        );

        if ($sizes === [] && $this->fallbackThumbnailSizes === []) {
            return $this->mediaFolderThumbnailSizes = [];
        }

        $configurationSizes = [];
        foreach ($sizes as $size) {
            $configurationSizes[$size['configuration_id']][] = [
                'media_thumbnail_size_id' => $size['media_thumbnail_size_id'],
                'width' => $size['width'],
                'height' => $size['height'],
            ];
        }

        /** @var list<array{folder_id: string, configuration_id: string, create_thumbnails: string}> $folderConfigurations */
        $folderConfigurations = $this->connection->fetchAllAssociative(
            'SELECT
                LOWER(HEX(mf.id)) AS folder_id,
                LOWER(HEX(mf.media_folder_configuration_id)) AS configuration_id,
                mfc.create_thumbnails
            FROM media_folder mf
            INNER JOIN media_folder_configuration mfc ON mf.media_folder_configuration_id = mfc.id'
        );

        $grouped = [];
        foreach ($folderConfigurations as $folderConfiguration) {
            if (!$folderConfiguration['create_thumbnails']) {
                $grouped[$folderConfiguration['folder_id']] = [];

                continue;
            }

            $grouped[$folderConfiguration['folder_id']] = $configurationSizes[$folderConfiguration['configuration_id']] ?? \array_map(
                static fn (array $size): array => [
                    'media_thumbnail_size_id' => Uuid::fromStringToHex(\sprintf('remote-thumbnail-fallback-%dx%d', $size['width'], $size['height'])),
                    'width' => (string) $size['width'],
                    'height' => (string) $size['height'],
                ],
                $this->fallbackThumbnailSizes
            );
        }

        return $this->mediaFolderThumbnailSizes = $grouped;
    }

    /**
     * A thumbnail URL of a vector graphic returns the original file at its own size,
     * so the width of the thumbnail in a srcset would make the browser shrink the image.
     */
    private function isVectorGraphic(MediaEntity|PartialEntity $mediaEntity): bool
    {
        $mediaType = $mediaEntity->has('mediaType') ? $mediaEntity->get('mediaType') : null;

        return $mediaType instanceof ImageType && $mediaType->is(ImageType::VECTOR_GRAPHIC);
    }

    private function getBaseUrl(): string
    {
        return \rtrim($this->filesystem->publicUrl(''), '/');
    }

    private function getUrl(MediaEntity|PartialEntity $mediaEntity, string $mediaUrl, string $width, string $height): ?string
    {
        return $this->extensions->publish(
            name: ResolveRemoteThumbnailUrlExtension::NAME,
            extension: new ResolveRemoteThumbnailUrlExtension(
                $mediaUrl,
                $mediaEntity->get('path'),
                $width,
                $height,
                $this->pattern,
                $mediaEntity->get('updatedAt') ?? $mediaEntity->get('createdAt'),
                $mediaEntity,
            ),
            function: static function (
                string $mediaUrl,
                string $mediaPath,
                string $width,
                string $height,
                string $pattern,
                ?\DateTimeInterface $mediaUpdatedAt,
                Entity $mediaEntity,
            ): string {
                if (Feature::isActive('v6.8.0.0')) {
                    $mediaPath = $mediaEntity->get('path');
                    \assert(\is_string($mediaPath));
                    $mediaUpdatedAt = $mediaEntity->get('updatedAt') ?? $mediaEntity->get('createdAt');
                    \assert($mediaUpdatedAt instanceof \DateTimeInterface || $mediaUpdatedAt === null);
                }

                $replacements = [
                    str_starts_with($mediaPath, 'http') ? '' : $mediaUrl,
                    $mediaPath,
                    $width,
                    $height,
                    (string) $mediaUpdatedAt?->getTimestamp() ?: '',
                ];

                $url = str_replace(
                    ['{mediaUrl}', '{mediaPath}', '{width}', '{height}', '{mediaUpdatedAt}'],
                    $replacements,
                    $pattern
                );

                return str_starts_with($mediaPath, 'http') ? ltrim($url, '/') : $url;
            }
        );
    }
}
