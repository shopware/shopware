<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\CmsPageCollection;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Framework\ContentSystem\Adapter\NoneSpecificationSource;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElements;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;

/**
 * Rebuilds a layout of the old CMS as the tree of a new, unsaved content-system layout, which the editor opens for
 * the author to complete and save. The tree is attached as a new scaffold, as a preset is inserted, so type
 * defaults, default bindings and default mappings apply. An element without a mapping fails the migration. Lives in
 * the old CMS namespace so it can be removed together with it. See README.md.
 *
 * @internal
 */
#[Package('discovery')]
class CmsPageMigrator
{
    private const LAYOUT_VERSION = '1.0.0';

    /**
     * The most characters a layout name takes, as in LayoutCopier.
     */
    private const MAX_NAME_LENGTH = 255;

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
        private readonly DraftLayoutDecoder $decoder,
        private readonly MutationPipeline $pipeline,
        private readonly AbstractContentSystemElementTypeRegistry $types,
        private readonly AbstractContentSystemBindingSpecificationRegistry $bindingRegistry,
        private readonly BindingApplicator $bindingApplicator,
        private readonly RootSourceRegistry $rootSourceRegistry,
        private readonly StoredTreeCodec $codec,
        private readonly Connection $connection,
    ) {
    }

    public function migrate(string $cmsPageId, Context $context): CmsPageMigrationResult
    {
        $page = $this->loadPage($cmsPageId, $context);
        $rootSource = self::ROOT_SOURCES[$page->getType()] ?? NoneSpecificationSource::ROOT_SOURCE;

        $payload = array_map(
            fn (CmsSectionEntity $section): array => $this->structure->convertSection($section, $rootSource)->toArray(),
            array_values($page->getSections()?->getElements() ?? []),
        );

        $mutation = new AttachElements($this->types, $this->decoder->decode($payload), $this->bindingRegistry, $this->bindingApplicator, isNewScaffold: true);
        $result = $this->pipeline->run($mutation, new StoredTree([], $rootSource), $this->rootSourceRegistry->resolveGated($rootSource, $context));

        return new CmsPageMigrationResult(
            $this->freeLayoutName($page->getTranslation('name') ?? $page->getName() ?? $page->getId()),
            $rootSource,
            $this->codec->encode($result->layout),
        );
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
     * A layout name is unique per version, so the name of a page migrated twice, or named like an existing layout,
     * gets a counter.
     */
    private function freeLayoutName(string $name): string
    {
        // The database compares, as its unique index does, so a name differing only in case or accents counts as taken.
        $candidate = $name;
        for ($counter = 2; $this->isLayoutNameTaken($candidate); ++$counter) {
            // The name is shortened for the counter, so a long name that is taken stays within the limit.
            $suffix = \sprintf(' (%d)', $counter);
            $candidate = mb_substr($name, 0, self::MAX_NAME_LENGTH - mb_strlen($suffix)) . $suffix;
        }

        return $candidate;
    }

    private function isLayoutNameTaken(string $name): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM content_layout WHERE version = :version AND name = :name',
            ['version' => self::LAYOUT_VERSION, 'name' => $name],
        ) !== false;
    }
}
