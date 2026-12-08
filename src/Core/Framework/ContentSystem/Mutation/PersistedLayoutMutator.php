<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation;

use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;

/**
 * Applies one structural mutation to a stored content_layout, either to its live tree or to the head of one of
 * its drafts; the persisted counterpart to {@see MutationPipeline}, which both targets run, consumer mirroring
 * included. Each answers the tree the write boundary stored and diagnoses that tree, so a type default the boundary
 * seeded is in the response.
 *
 * @internal
 *
 * @final
 */
#[Package('framework')]
readonly class PersistedLayoutMutator
{
    /**
     * @param EntityRepository<ContentLayoutCollection> $contentLayoutRepository
     */
    public function __construct(
        private EntityRepository $contentLayoutRepository,
        private RootSourceRegistry $rootSourceRegistry,
        private LayoutDiagnostics $diagnostics,
        private MutationPipeline $pipeline,
        private LayoutRevisionService $revisions,
    ) {
    }

    /**
     * Writes the mutated live tree as the new live revision through the full write gate. `$expectedHeadRevisionId`
     * is the live revision the caller last saw.
     */
    public function mutate(string $layoutId, string $expectedHeadRevisionId, LayoutMutation $mutation, Context $context): LiveMutationResult
    {
        $writePrivilege = $this->checkWritePrivilege($mutation, $context);

        $run = null;
        $edited = $this->revisions->edit(
            $layoutId,
            $expectedHeadRevisionId,
            function (array $live) use ($layoutId, $mutation, $context, &$run): StoredTree {
                $run = $this->run($layoutId, $mutation, $live, $context);

                return $run['result']->layout;
            },
            $writePrivilege !== null,
            $context,
        );

        \assert($run !== null);

        return new LiveMutationResult($this->stored($run, $edited['layout']), $edited['revisionId']);
    }

    /**
     * Applies the mutation to the head of a draft and appends the result as one revision; the live layout is not
     * written. The result is admitted for well-formedness only, so only publishing enforces resolvability.
     */
    public function mutateDraft(string $layoutId, string $draftId, string $expectedHeadRevisionId, LayoutMutation $mutation, Context $context): DraftMutationResult
    {
        $this->checkWritePrivilege($mutation, $context);

        $run = null;
        $appended = $this->revisions->appendRevision(
            $layoutId,
            $draftId,
            $expectedHeadRevisionId,
            function (array $head) use ($layoutId, $mutation, $context, &$run): StoredTree {
                $run = $this->run($layoutId, $mutation, $head, $context);

                return $run['result']->layout;
            },
            $context,
        );

        \assert($run !== null);

        return new DraftMutationResult($this->stored($run, $appended['layout']), $appended['draft']);
    }

    /**
     * A declared write privilege lets the write run in system scope, where the DAL checks no privilege, so it is
     * checked before anything else: a caller lacking it gets the 403 ahead of any read, 404, 409 or 400.
     */
    private function checkWritePrivilege(LayoutMutation $mutation, Context $context): ?string
    {
        $writePrivilege = $mutation->writePrivilege();

        if ($writePrivilege !== null && !$context->isAllowed($writePrivilege)) {
            throw ContentSystemException::missingPrivileges([$writePrivilege]);
        }

        return $writePrivilege;
    }

    /**
     * @param list<StoredElement> $tree
     *
     * @return array{result: MutationResult, rootSource: ?string, rootContext: list<ProvidedContext>|null}
     */
    private function run(string $layoutId, LayoutMutation $mutation, array $tree, Context $context): array
    {
        $rootSource = $this->load($layoutId, $context)->getRootSource();
        $rootContext = $this->rootSourceRegistry->resolveGated($rootSource, $context);

        return [
            'result' => $this->pipeline->run($mutation, new StoredTree($tree, $rootSource), $rootContext),
            'rootSource' => $rootSource,
            'rootContext' => $rootContext,
        ];
    }

    /**
     * @param array{result: MutationResult, rootSource: ?string, rootContext: list<ProvidedContext>|null} $run
     * @param list<StoredElement> $stored
     */
    private function stored(array $run, array $stored): MutationResult
    {
        return $run['result']->withStoredLayout(
            new StoredTree($stored, $run['rootSource']),
            $this->diagnostics->analyze($stored, $run['rootContext'], $run['rootSource']),
        );
    }

    private function load(string $layoutId, Context $context): ContentLayoutEntity
    {
        $layout = $this->contentLayoutRepository->search(new Criteria([$layoutId]), $context)->getEntities()->first();

        if (!$layout instanceof ContentLayoutEntity) {
            throw ContentSystemException::contentLayoutNotFound($layoutId);
        }

        return $layout;
    }
}
