<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\AiOrigin;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IterableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexer;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\PostUpdateIndexer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Detects the AI origin of images that were uploaded before the detection existed.
 * Uploads detect it themselves, so this indexer does not react to writes. It runs only after the update that adds the field,
 * not with `dal:refresh:index`, and always on the message queue, because it reads every image file from the storage.
 *
 * @internal
 */
#[Package('discovery')]
class MediaAiOriginIndexer extends PostUpdateIndexer
{
    public const NAME = 'media.ai_origin.indexer';

    /**
     * The file extensions of the core format readers.
     */
    private const FILE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(
        private readonly IteratorFactory $iteratorFactory,
        private readonly MediaDefinition $mediaDefinition,
        private readonly Connection $connection,
        private readonly EntityRepository $mediaRepository,
        private readonly AiOriginDetector $aiOriginDetector,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function iterate(?array $offset): ?EntityIndexingMessage
    {
        $iterator = $this->createIterator($offset);

        $ids = $iterator->fetch();
        if ($ids === []) {
            return null;
        }

        return new EntityIndexingMessage(array_values($ids), $iterator->getOffset(), forceQueue: true);
    }

    public function handle(EntityIndexingMessage $message): void
    {
        $ids = $message->getData();
        if (!\is_array($ids) || $ids === []) {
            return;
        }

        $images = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(`id`)) AS `id`, `path`, `file_extension`, `private` FROM `media`
            WHERE `id` IN (:ids) AND `ai_origin` IS NULL AND `path` IS NOT NULL',
            ['ids' => Uuid::fromHexToBytesList($ids)],
            ['ids' => ArrayParameterType::BINARY],
        );

        $updates = [];
        foreach ($images as $image) {
            try {
                $origin = $this->aiOriginDetector->detectFromStorage((string) $image['path'], (string) $image['file_extension'], (bool) $image['private']);
            } catch (\Throwable) {
                continue; // one unreadable file must not fail the whole batch
            }

            if ($origin !== null) {
                $updates[] = ['id' => $image['id'], 'aiOrigin' => $origin->value];
            }
        }

        if ($updates !== []) {
            $this->mediaRepository->update($updates, $message->getContext());
        }
    }

    public function getTotal(): int
    {
        return $this->createIterator(null)->fetchCount();
    }

    public function getDecorated(): EntityIndexer
    {
        throw new DecorationPatternException(static::class);
    }

    /**
     * Only media with a file extension of a format reader; the extension does not change while the indexer runs.
     *
     * @param array{offset: int|null}|null $offset
     */
    private function createIterator(?array $offset): IterableQuery
    {
        $iterator = $this->iteratorFactory->createIterator($this->mediaDefinition, $offset);
        $iterator->getQuery()
            ->andWhere('LOWER(`media`.`file_extension`) IN (:fileExtensions)')
            ->setParameter('fileExtensions', self::FILE_EXTENSIONS, ArrayParameterType::STRING);

        return $iterator;
    }
}
