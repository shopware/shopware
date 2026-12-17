<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutCopier;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('framework')]
class LayoutCopierTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private Context $context;

    private LayoutCopier $copier;

    private LayoutOverviewFixtures $fixtures;

    private bool $isCopyNameTaken = false;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->copier = static::getContainer()->get(LayoutCopier::class);
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer());
    }

    #[Group('spec:ES-MANAGE-044')]
    #[TestDox('copies the live tree and the root source of a layout under its name with "(Copy)", and nothing uses the copy')]
    public function testCopiesALayoutThatNothingUses(): void
    {
        $originalId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $landingPageId = Uuid::randomHex();
        static::getContainer()->get('landing_page.repository')->create([[
            'id' => $landingPageId,
            'name' => 'Summer sale',
            'url' => 'summer-sale',
            'active' => true,
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
        ]], $this->context);
        static::getContainer()->get('landing_page_content_layout.repository')->create([[
            'landingPageId' => $landingPageId,
            'contentLayoutId' => $originalId,
        ]], $this->context);
        $labelManager = static::getContainer()->get(LayoutLabelManager::class);
        $labelManager->assignLabel($labelManager->createLabel('Legal', 'grey')['id'], [$originalId]);

        $copied = $this->copier->copy($originalId, $this->context);

        static::assertSame('Summer sale (Copy)', $copied['name']);
        static::assertFalse($copied['originalHasUnpublishedChanges']);
        $copy = $this->getLayout($copied['id']);
        static::assertSame('Summer sale (Copy)', $copy->getName());
        static::assertSame('1.0.0', $copy->getVersion());
        static::assertSame('landing_page', $copy->getRootSource());
        static::assertSame(['first', 'second', 'third'], array_map(static fn (StoredElement $element): string => $element->id, $copy->getLayout()));
        static::assertNotSame('', static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($copied['id']));
        static::assertSame(0, $this->countRows('landing_page_content_layout', $copied['id']));
        static::assertSame(0, $this->countRows('content_layout_label_mapping', $copied['id']));
        static::assertSame(1, $this->countRows('landing_page_content_layout', $originalId));
        $unused = static::getContainer()->get(LayoutOverviewLoader::class)->loadPage(
            new LayoutOverviewQuery(view: LayoutOverviewQuery::VIEW_UNUSED),
            $this->context,
        );
        static::assertSame(['Summer sale (Copy)'], array_column($unused['items'], 'name'));
    }

    #[TestDox('numbers a copy when a layout has the name of the copy already, also in a different case')]
    public function testNumbersACopyWhoseNameIsTaken(): void
    {
        $originalId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('SUMMER SALE (COPY)', 'landing_page');

        static::assertSame('Summer sale (Copy 2)', $this->copier->copy($originalId, $this->context)['name']);
        static::assertSame('Summer sale (Copy 3)', $this->copier->copy($originalId, $this->context)['name']);
    }

    #[TestDox('takes the next number when a different request takes the name of the copy right before its write')]
    public function testTakesTheNextNumberWhenTheNameIsTakenBeforeTheWrite(): void
    {
        $originalId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $container = static::getContainer();
        $racingRevisionService = static::createStub(LayoutRevisionService::class);
        $racingRevisionService->method('write')->willReturnCallback($this->writeAfterADifferentRequestTookTheCopyName(...));
        $copier = new LayoutCopier($container->get(Connection::class), $racingRevisionService, $container->get('content_layout.repository'));

        $copy = $copier->copy($originalId, $this->context);

        static::assertSame('Summer sale (Copy 2)', $copy['name']);
        static::assertEqualsCanonicalizing(['Summer sale', 'Summer sale (Copy)', 'Summer sale (Copy 2)'], $this->layoutNames());
    }

    #[TestDox('numbers a copy when a layout has the name of the copy already with different accents')]
    public function testNumbersACopyWhoseNameIsTakenWithDifferentAccents(): void
    {
        $originalId = $this->fixtures->createLayout('Cafe', 'landing_page');
        $this->fixtures->createLayout('Café (Copy)', 'landing_page');

        static::assertSame('Cafe (Copy 2)', $this->copier->copy($originalId, $this->context)['name']);
    }

    #[TestDox('shortens a long name so the name of the copy has at most 255 characters')]
    public function testShortensALongName(): void
    {
        $originalId = $this->fixtures->createLayout(str_repeat('a', 255), 'product');

        $name = $this->copier->copy($originalId, $this->context)['name'];

        static::assertSame(str_repeat('a', 248) . ' (Copy)', $name);
    }

    #[TestDox('copies the live tree without the changes of a draft, tells that the original has them, and keeps the draft')]
    public function testCopiesTheLiveTreeWithoutTheChangesOfADraft(): void
    {
        $originalId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $revisionService = static::getContainer()->get(LayoutRevisionService::class);
        $draft = $revisionService->createDraft($originalId, $this->context);
        $draft = $revisionService->appendRevision(
            $originalId,
            $draft->id,
            $draft->head,
            /** @param list<StoredElement> $head */
            static fn (array $head): StoredTree => new StoredTree(\array_slice($head, 0, -1)),
            $this->context,
        )['draft'];

        $copied = $this->copier->copy($originalId, $this->context);

        static::assertTrue($copied['originalHasUnpublishedChanges']);
        static::assertCount(3, $this->getLayout($copied['id'])->getLayout());
        $kept = $revisionService->getDraft($originalId, $draft->id);
        static::assertSame($draft->head, $kept['draft']->head);
        static::assertCount(2, $kept['layout']);
    }

    #[TestDox('copies nothing when no layout has the id')]
    public function testUnknownLayoutIsNotFound(): void
    {
        $this->expectExceptionObject(ContentSystemException::contentLayoutNotFound(Defaults::LANGUAGE_SYSTEM));

        $this->copier->copy(Defaults::LANGUAGE_SYSTEM, $this->context);
    }

    /**
     * @param list<array{id: string, expectedHeadRevisionId: string|null, layout: StoredTree, fields: array<string, mixed>}> $rows
     *
     * @return array<string, string>
     */
    private function writeAfterADifferentRequestTookTheCopyName(array $rows, Context $context): array
    {
        if (!$this->isCopyNameTaken) {
            $this->isCopyNameTaken = true;
            $this->fixtures->createLayout('Summer sale (Copy)', 'landing_page');
        }

        return static::getContainer()->get(LayoutRevisionService::class)->write($rows, $context);
    }

    /**
     * @return list<string>
     */
    private function layoutNames(): array
    {
        return array_values(array_map('strval', static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT `name` FROM `content_layout` WHERE `name` LIKE \'Summer sale%\''
        )));
    }

    private function getLayout(string $id): ContentLayoutEntity
    {
        /** @var ContentLayoutCollection $layouts */
        $layouts = static::getContainer()->get('content_layout.repository')->search(new Criteria([$id]), $this->context)->getEntities();
        $layout = $layouts->get($id);
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    private function countRows(string $table, string $layoutId): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            \sprintf('SELECT COUNT(*) FROM `%s` WHERE `content_layout_id` = :id', $table),
            ['id' => Uuid::fromHexToBytes($layoutId)],
        );
    }
}
