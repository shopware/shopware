<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\CmsPageCollection;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Rebuilds a layout of the old CMS as a content-system layout and saves it. Every element the migration cannot
 * carry over becomes a placeholder, so the saved layout always renders. Lives in the old CMS namespace so it can
 * be removed together with it. See README.md.
 *
 * @internal
 */
#[Package('discovery')]
class CmsPageMigrator
{
    private const LAYOUT_VERSION = '1.0.0';

    /**
     * The root source a page type is migrated to. Shop pages are assigned to categories in the old CMS.
     */
    private const ROOT_SOURCES = [
        'product_detail' => 'product',
        'product_list' => 'category',
        'page' => 'category',
        'landingpage' => 'landing_page',
    ];

    /**
     * @param EntityRepository<CmsPageCollection> $cmsPageRepository
     */
    public function __construct(
        private readonly EntityRepository $cmsPageRepository,
        private readonly CmsLayoutStructureConverter $structure,
        private readonly CmsMigratedLayoutAdmission $admission,
        private readonly LayoutRevisionService $revisions,
        private readonly Connection $connection,
    ) {
    }

    public function migrate(string $cmsPageId, Context $context, bool $dryRun = false): CmsPageMigrationResult
    {
        $page = $this->loadPage($cmsPageId, $context);
        $notes = new CmsMigrationNotes();

        $rootSource = self::ROOT_SOURCES[$page->getType()] ?? 'none';
        if (!isset(self::ROOT_SOURCES[$page->getType()])) {
            $notes->add(\sprintf('Page type "%s" has no known root source, the layout is migrated without one ("none").', $page->getType()));
        }

        $payload = array_map(
            fn (CmsSectionEntity $section): array => $this->structure->convertSection($section, $rootSource, $notes),
            array_values($page->getSections()?->getElements() ?? []),
        );

        [$payload, $result] = $this->admission->admit($payload, $rootSource, $context, $notes);
        if ($dryRun) {
            return new CmsPageMigrationResult(null, $rootSource, $payload, $notes->all());
        }

        $layoutId = Uuid::randomHex();
        $this->revisions->write([[
            'id' => $layoutId,
            'expectedHeadRevisionId' => null,
            'layout' => $result->layout,
            'fields' => [
                'name' => $this->freeLayoutName($page->getTranslation('name') ?? $page->getName() ?? $page->getId()),
                'version' => self::LAYOUT_VERSION,
                'rootSource' => $rootSource,
            ],
        ]], $context);

        return new CmsPageMigrationResult($layoutId, $rootSource, $payload, $notes->all());
    }

    private function loadPage(string $cmsPageId, Context $context): CmsPageEntity
    {
        $criteria = new Criteria([$cmsPageId]);
        $criteria->addAssociation('sections.blocks.slots.translations');
        $criteria->getAssociation('sections')->addSorting(new FieldSorting('position'));
        $criteria->getAssociation('sections.blocks')->addSorting(new FieldSorting('position'));

        $page = $this->cmsPageRepository->search($criteria, $context)->getEntities()->first();
        if (!$page instanceof CmsPageEntity) {
            throw CmsException::pageNotFound($cmsPageId);
        }

        return $page;
    }

    /**
     * A layout name is unique per version, so a page migrated twice, or named like an existing layout, gets a counter.
     */
    private function freeLayoutName(string $name): string
    {
        $taken = array_flip($this->connection->fetchFirstColumn(
            'SELECT name FROM content_layout WHERE version = :version AND (name = :name OR name LIKE :pattern)',
            ['version' => self::LAYOUT_VERSION, 'name' => $name, 'pattern' => addcslashes($name, '%_\\') . ' (%)'],
        ));

        $candidate = $name;
        for ($counter = 2; isset($taken[$candidate]); ++$counter) {
            $candidate = \sprintf('%s (%d)', $name, $counter);
        }

        return $candidate;
    }
}
