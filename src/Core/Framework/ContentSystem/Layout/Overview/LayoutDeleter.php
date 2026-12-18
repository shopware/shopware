<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\LandingPage\LandingPageCollection;
use Shopware\Core\Content\LandingPage\LandingPageDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutDefaultReader;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutRowLock;
use Shopware\Core\Framework\ContentSystem\Workspace\ContentWorkspaceCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Deletes a layout for the Layout overview of the Experience Studio, all or nothing: its assignments to products,
 * categories and landing pages, the landing pages of a page, its frames on the canvas of each workspace, and the
 * layout with its revisions, drafts and labels commit in one transaction.
 *
 * A landing page without its page has nothing to show, so the delete of a page deletes each landing page that shows
 * only this page. A landing page that has something else to show stays: the delete removes only the rows of the page
 * from it. It has something else to show when it shows a different page, for all sales channels or in a single sales
 * channel, or when it has a Shopping Experiences layout, see {@see self::LANDING_PAGE_HAS_OTHER_CONTENT}. The sales
 * channels of the removed rows then show the page for all sales channels, or the Shopping Experiences layout, or
 * nothing.
 *
 * The assignments and the landing pages are deleted in the system scope, after the check of the caller's privilege to
 * delete layouts: they go with the layout. The deleter role of the Experience Studio grants no privilege on assignments
 * or landing pages, because it would allow the change of any assignment or landing page through the generic API, and
 * only the editor role changes assignments. The delete is narrow on purpose. It removes only the assignment rows of the
 * deleted layout, which are all rows of the landing pages it deletes.
 *
 * The assignments alone do not tell which landing pages belong to the page: the editor role may remove every other
 * assignment of any landing page and assign a page to it, so that the landing page shows only this page. Without the
 * privilege to delete landing pages, the delete therefore removes only the landing page that the Overview created with
 * the page, which {@see LayoutCreator} records in `content_layout_landing_page`. Each other landing page that the delete
 * would remove needs the caller's `landing_page:delete`, and without it the delete changes nothing.
 *
 * A layout that is the default of its kind, for all sales channels or for one, is not deleted: each product or
 * category without a layout of its own needs the default. The check comes before any row changes, so the Overview gets
 * its own error; {@see \Shopware\Core\Framework\ContentSystem\Validation\ContentLayoutDefaultValidator} guards every
 * other delete of a layout. The assignment entities are the ones of the {@see ContentLayoutAssignableIndex}, and the
 * defaults are the ones the {@see ContentLayoutDefaultReader} reads.
 *
 * The delete runs under the {@see LayoutRowLock} of the layout, and so does {@see LayoutDefaultChanger::makeDefault()}:
 * the one that locks first finishes, and the other one then sees its result. Every check reads after the lock, so a
 * default or a landing page that a different request saved before is not missed. With the number of landing pages
 * that the caller confirmed, the delete of a page refuses when it would remove a different number: a different user
 * assigned the page to a landing page, or removed it from one, after the caller showed the number.
 *
 * The assignments and the landing pages are deleted through the DAL, so the caches of the products, categories and
 * landing pages that showed the layout are invalidated. The frames are removed in the system scope: they belong to the
 * layout, and a user who may delete a layout does not need the privilege to change workspaces.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutDeleterTest
 */
#[Package('framework')]
readonly class LayoutDeleter
{
    /**
     * The landing page of the `landing_page_content_layout` row `assignment`, in the live version. A deleted landing
     * page leaves its rows, because `landing_page_id` has no foreign key, and the join leaves these rows out. The
     * delete and the Overview count the landing pages of a page with this join, see {@see LayoutOverviewStatement}.
     */
    public const JOIN_LANDING_PAGE = 'INNER JOIN `landing_page`
        ON `landing_page`.`id` = `assignment`.`landing_page_id`
            AND `landing_page`.`version_id` = UNHEX(\'' . Defaults::LIVE_VERSION . '\')';

    /**
     * Whether the landing page of the `landing_page_content_layout` row `assignment` has something to show without the
     * layout of the row: a different layout, for all sales channels or in a single sales channel, or a Shopping
     * Experiences layout. The delete of the layout of the row then keeps the landing page. The Overview counts the
     * landing pages of a page by the same condition, see {@see LayoutOverviewStatement}.
     */
    public const LANDING_PAGE_HAS_OTHER_CONTENT = '(EXISTS(
        SELECT 1 FROM `landing_page_content_layout` `different_page`
        WHERE `different_page`.`landing_page_id` = `assignment`.`landing_page_id`
            AND `different_page`.`content_layout_id` <> `assignment`.`content_layout_id`
    ) OR EXISTS(
        SELECT 1 FROM `landing_page` `shopping_experience`
        WHERE `shopping_experience`.`id` = `assignment`.`landing_page_id`
            AND `shopping_experience`.`version_id` = UNHEX(\'' . Defaults::LIVE_VERSION . '\')
            AND `shopping_experience`.`cms_page_id` IS NOT NULL
    ))';

    /**
     * @param EntityRepository<ContentLayoutCollection> $layoutRepository
     * @param EntityRepository<LandingPageCollection> $landingPageRepository
     * @param EntityRepository<ContentWorkspaceCollection> $workspaceRepository
     */
    public function __construct(
        private Connection $connection,
        private DefinitionInstanceRegistry $registry,
        private ContentLayoutAssignableIndex $assignableIndex,
        private ContentLayoutDefaultReader $defaultReader,
        private EntityRepository $layoutRepository,
        private EntityRepository $landingPageRepository,
        private EntityRepository $workspaceRepository,
        private LayoutRowLock $rowLock,
    ) {
    }

    /**
     * @param int|null $landingPageCount the number of landing pages the caller confirmed the delete of a page with, or
     *                                   `null` for no check
     */
    public function delete(string $layoutId, Context $context, ?int $landingPageCount = null): void
    {
        $this->rowLock->run($layoutId, function () use ($layoutId, $context, $landingPageCount): void {
            $rootSource = (string) $this->connection->fetchOne(
                'SELECT `root_source` FROM `content_layout` WHERE `id` = :id',
                ['id' => Uuid::fromHexToBytes($layoutId)],
            );

            if (\in_array(strtolower($layoutId), $this->defaultReader->getDefaultLayoutIds(), true)) {
                throw ContentSystemException::layoutIsDefault($layoutId);
            }

            $landingPageIds = $rootSource === LayoutOverviewKind::Page->value
                ? $this->fetchLandingPageIds($layoutId)
                : [];

            if ($landingPageCount !== null && $landingPageCount !== \count($landingPageIds)) {
                throw ContentSystemException::layoutLandingPagesChanged($layoutId, $landingPageCount, \count($landingPageIds));
            }

            $assignments = $this->fetchAssignments($layoutId);

            // The DAL checks the privilege too, but only after the assignments, the landing pages and the frames are gone.
            $missing = $context->isAllowed(ContentLayoutDefinition::ENTITY_NAME . ':delete') ? [] : [ContentLayoutDefinition::ENTITY_NAME . ':delete'];

            if (array_diff($landingPageIds, $this->fetchCreatedLandingPageIds($layoutId)) !== [] && !$context->isAllowed(LandingPageDefinition::ENTITY_NAME . ':delete')) {
                $missing[] = LandingPageDefinition::ENTITY_NAME . ':delete';
            }

            if ($missing !== []) {
                throw ContentSystemException::missingPrivileges($missing);
            }

            $context->scope(Context::SYSTEM_SCOPE, function (Context $systemContext) use ($assignments, $landingPageIds): void {
                foreach ($assignments as $entityName => $ids) {
                    $this->registry->getRepository($entityName)->delete(array_map(static fn (string $id): array => ['id' => $id], $ids), $systemContext);
                }

                if ($landingPageIds !== []) {
                    $this->landingPageRepository->delete(array_map(static fn (string $id): array => ['id' => $id], $landingPageIds), $systemContext);
                }
            });

            $this->removeFrames($layoutId, $context);

            $this->layoutRepository->delete([['id' => $layoutId]], $context);
        });
    }

    /**
     * @return list<string> the landing pages the delete removes: they exist, show the page in at least one sales
     *                      channel, and have nothing else to show
     */
    private function fetchLandingPageIds(string $layoutId): array
    {
        return array_values(array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(`assignment`.`landing_page_id`)) FROM `landing_page_content_layout` `assignment`
             ' . self::JOIN_LANDING_PAGE . '
             WHERE `assignment`.`content_layout_id` = :id AND NOT ' . self::LANDING_PAGE_HAS_OTHER_CONTENT,
            ['id' => Uuid::fromHexToBytes($layoutId)],
        )));
    }

    /**
     * @return list<string> the landing pages that the Overview created with the page
     */
    private function fetchCreatedLandingPageIds(string $layoutId): array
    {
        return array_values(array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(`landing_page_id`)) FROM `content_layout_landing_page`
             WHERE `content_layout_id` = :id AND `landing_page_version_id` = :liveVersion',
            ['id' => Uuid::fromHexToBytes($layoutId), 'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        )));
    }

    /**
     * Every assignment row of the layout, also on a landing page that stays, and the row that a deleted landing page
     * left. A landing page that the delete removes shows only the layout, so these are all of its rows.
     *
     * @return array<string, non-empty-list<string>> assignment ids, keyed by assignment entity
     */
    private function fetchAssignments(string $layoutId): array
    {
        $assignments = [];

        foreach ($this->assignableIndex->getDefinitions() as $definition) {
            $entityName = $definition->getEntityName();
            $ids = $this->connection->fetchFirstColumn(
                \sprintf('SELECT LOWER(HEX(`id`)) FROM `%s` WHERE `content_layout_id` = :id', $entityName),
                ['id' => Uuid::fromHexToBytes($layoutId)],
            );

            if ($ids !== []) {
                $assignments[$entityName] = array_values(array_map('strval', $ids));
            }
        }

        return $assignments;
    }

    /**
     * The read locks each workspace it changes until the transaction commits, so a save of the workspace by a
     * different user is not overwritten by the configuration read here.
     */
    private function removeFrames(string $layoutId, Context $context): void
    {
        $workspaces = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(`id`)) AS `id`, `configuration` FROM `content_workspace` WHERE JSON_CONTAINS(JSON_EXTRACT(`configuration`, \'$.frames[*].layoutId\'), JSON_QUOTE(:layoutId)) FOR UPDATE',
            ['layoutId' => $layoutId],
        );

        $updates = [];
        foreach ($workspaces as $workspace) {
            $configuration = json_decode((string) $workspace['configuration'], true, 512, \JSON_THROW_ON_ERROR);
            $configuration['frames'] = array_values(array_filter(
                $configuration['frames'],
                static fn (array $frame): bool => $frame['layoutId'] !== $layoutId,
            ));
            $updates[] = ['id' => (string) $workspace['id'], 'configuration' => $configuration];
        }

        if ($updates !== []) {
            $context->scope(Context::SYSTEM_SCOPE, fn (Context $systemContext): EntityWrittenContainerEvent => $this->workspaceRepository->update($updates, $systemContext));
        }
    }
}
