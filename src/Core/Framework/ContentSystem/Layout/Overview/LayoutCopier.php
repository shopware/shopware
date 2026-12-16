<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Copies a layout for the Layout overview of the Experience Studio. The copy is a new layout with the live tree of
 * the original, so it has none of the changes of the drafts of the original. Its name is the name of the original
 * with " (Copy)" at the end, or " (Copy 2)" and higher when a layout has that name already. Nothing uses the copy: it
 * has no assignment, no landing page and no label.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutCopierTest
 */
#[Package('framework')]
readonly class LayoutCopier
{
    private const INITIAL_VERSION = '1.0.0';

    private const MAX_NAME_LENGTH = 255;

    /**
     * @param EntityRepository<ContentLayoutCollection> $layoutRepository
     */
    public function __construct(
        private Connection $connection,
        private LayoutRevisionService $revisionService,
        private EntityRepository $layoutRepository,
    ) {
    }

    /**
     * @return array{id: string, name: string, originalHasUnpublishedChanges: bool}
     */
    public function copy(string $layoutId, Context $context): array
    {
        $original = $this->layoutRepository->search(new Criteria([$layoutId]), $context)->getEntities()->get($layoutId);

        if (!$original instanceof ContentLayoutEntity) {
            throw ContentSystemException::contentLayoutNotFound($layoutId);
        }

        $copyId = Uuid::randomHex();
        $name = $this->copyName($original->getName());

        $this->revisionService->write([[
            'id' => $copyId,
            'expectedHeadRevisionId' => null,
            'layout' => new StoredTree($original->getLayout()),
            'fields' => ['name' => $name, 'version' => self::INITIAL_VERSION, 'rootSource' => $original->getRootSource()],
        ]], $context);

        return ['id' => $copyId, 'name' => $name, 'originalHasUnpublishedChanges' => $this->hasUnpublishedChanges($layoutId)];
    }

    /**
     * The first of " (Copy)", " (Copy 2)", " (Copy 3)" and so on that makes a name no layout has. The database compares
     * the names in the collation of the unique index of `content_layout`, which ignores case and accents, and a long
     * name is shortened to fit the suffix.
     */
    private function copyName(string $name): string
    {
        for ($number = 1;; ++$number) {
            $suffix = $number === 1 ? ' (Copy)' : \sprintf(' (Copy %d)', $number);
            $candidate = mb_substr($name, 0, self::MAX_NAME_LENGTH - mb_strlen($suffix)) . $suffix;

            if ($this->connection->fetchOne('SELECT 1 FROM `content_layout` WHERE `name` = :name LIMIT 1', ['name' => $candidate]) === false) {
                return $candidate;
            }
        }
    }

    /**
     * The rule of the overview status: a draft whose head is not the revision it was opened from.
     */
    private function hasUnpublishedChanges(string $layoutId): bool
    {
        return (bool) $this->connection->fetchOne(
            <<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM `content_layout_draft`
                    WHERE `content_layout_id` = :id AND `head_revision_id` <> `base_revision_id`
                )
                SQL,
            ['id' => Uuid::fromHexToBytes($layoutId)],
        );
    }
}
