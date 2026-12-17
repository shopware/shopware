<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Revision;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionStore;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;

/**
 * @internal
 */
#[Package('framework')]
class LayoutRevisionStoreTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    #[TestDox('finds the tree of a revision only through the layout it belongs to')]
    public function testTreeOfAnotherLayoutsRevisionIsNotFound(): void
    {
        $layoutId = $this->createLayout();
        $otherLayoutId = $this->createLayout();
        $otherRevision = static::getContainer()->get(LayoutRevisionService::class)
            ->createDraft($otherLayoutId, Context::createDefaultContext())
            ->head;

        $store = static::getContainer()->get(LayoutRevisionStore::class);

        static::assertNotNull($store->tree($otherLayoutId, $otherRevision));
        static::assertNull($store->tree($layoutId, $otherRevision));
    }

    #[TestDox('compares the layout column only with a revision of the same layout, even when another layout\'s revision holds the same tree')]
    public function testDivergentLayoutChecksumOfAnotherLayoutsRevisionIsNotFound(): void
    {
        $layoutId = $this->createLayout();
        $otherLayoutId = $this->createLayout();
        $otherRevision = static::getContainer()->get(LayoutRevisionService::class)
            ->createDraft($otherLayoutId, Context::createDefaultContext())
            ->head;

        $this->expectExceptionObject(ContentSystemException::contentLayoutRevisionNotFound($layoutId, $otherRevision));

        static::getContainer()->get(LayoutRevisionStore::class)->divergentLayoutChecksum($layoutId, $otherRevision);
    }

    #[TestDox('counts the live epoch per layout, so a rollback of one layout leaves the epoch of another at zero')]
    public function testLiveEpochIsCountedPerLayout(): void
    {
        $rolledBackId = $this->createLayout();
        $otherLayoutId = $this->createLayout();
        $service = static::getContainer()->get(LayoutRevisionService::class);
        $store = static::getContainer()->get(LayoutRevisionStore::class);
        $rolledBackRevision = $service->createDraft($rolledBackId, Context::createDefaultContext())->base;
        $store->recordLive($rolledBackId, $rolledBackRevision, new \DateTimeImmutable(), null, publication: false, forward: false);

        $service->createDraft($otherLayoutId, Context::createDefaultContext());

        static::assertSame(1, $store->liveEpoch($rolledBackId));
        static::assertSame(0, $store->liveEpoch($otherLayoutId));
    }

    #[TestDox('finds the publication of a layout named by an upper-case id, as a route path may name it')]
    public function testPublicationOfAnUpperCaseId(): void
    {
        $layoutId = $this->createLayout();

        $store = static::getContainer()->get(LayoutRevisionStore::class);

        static::assertEquals($store->publication($layoutId), $store->publication(strtoupper($layoutId)));
        static::assertNotNull($store->publication($layoutId));
    }

    private function createLayout(): string
    {
        $id = Uuid::randomHex();

        $this->repository()->create([[
            'id' => $id,
            'name' => 'revision-store-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'rootAssociations' => [],
            'layout' => [['id' => 'element', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]],
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
