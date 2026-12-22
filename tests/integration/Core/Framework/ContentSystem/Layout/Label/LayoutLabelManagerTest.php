<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Label;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewFixtures;

/**
 * @internal
 */
#[Package('framework')]
class LayoutLabelManagerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private LayoutLabelManager $labelManager;

    private LayoutOverviewFixtures $fixtures;

    protected function setUp(): void
    {
        $this->labelManager = static::getContainer()->get(LayoutLabelManager::class);
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer());
    }

    #[Group('spec:ES-OVERVIEW-020')]
    #[TestDox('lists no label when none exists')]
    public function testListsNoLabelWhenNoneExists(): void
    {
        $this->fixtures->createLayout('Summer sale', 'landing_page');

        static::assertSame([], $this->labelManager->loadLabels());
    }

    #[Group('spec:ES-OVERVIEW-020')]
    #[TestDox('lists each label with the number of the layouts that have it, without naming them')]
    public function testListsEachLabelWithItsLayouts(): void
    {
        $layoutIds = array_map(fn (int $number): string => $this->fixtures->createLayout('Page ' . $number, 'landing_page'), range(1, 7));
        $legal = $this->labelManager->createLabel('Legal', 'grey');
        $autumn = $this->labelManager->createLabel('Autumn 2026', 'orange');
        $legalLayoutIds = \array_slice($layoutIds, 0, 6);
        $autumnLayoutIds = \array_slice($layoutIds, 3, 4);
        $this->labelManager->assignLabel($legal['id'], $legalLayoutIds);
        $this->labelManager->assignLabel($autumn['id'], $autumnLayoutIds);

        static::assertSame([
            ['id' => $autumn['id'], 'name' => 'Autumn 2026', 'color' => 'orange', 'itemCount' => 4],
            ['id' => $legal['id'], 'name' => 'Legal', 'color' => 'grey', 'itemCount' => 6],
        ], $this->labelManager->loadLabels());
    }

    #[TestDox('lists a label that no layout has with no items')]
    public function testListsALabelWithoutLayouts(): void
    {
        $label = $this->labelManager->createLabel('Legal', 'grey');

        static::assertSame([[...$label, 'itemCount' => 0]], $this->labelManager->loadLabels());
    }

    #[TestDox('stores the name of a label without the spaces around it')]
    public function testCreateTrimsTheName(): void
    {
        $label = $this->labelManager->createLabel('  Legal ', 'grey');

        static::assertSame('Legal', $label['name']);
        static::assertSame(['Legal'], array_column($this->labelManager->loadLabels(), 'name'));
    }

    #[TestDox('does not create a second label with the name of another')]
    public function testCreateRejectsANameThatExists(): void
    {
        $this->labelManager->createLabel('Legal', 'grey');

        try {
            $this->labelManager->createLabel(' Legal', 'red');
            static::fail('A second label with the same name was created.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_LABEL_NAME_NOT_UNIQUE, $exception->getErrorCode());
        }

        static::assertSame(['grey'], array_column($this->labelManager->loadLabels(), 'color'));
    }

    #[TestDox('keeps labels apart whose names differ only in case or accents, and lists them by name regardless of case')]
    public function testNamesThatDifferInCaseOrAccentsAreDifferentLabels(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $sale = $this->labelManager->createLabel('Sale', 'grey');
        $lowerSale = $this->labelManager->createLabel('sale', 'red');
        $accentedSale = $this->labelManager->createLabel('Säle', 'teal');
        $result = $this->labelManager->createAndAssignLabel('apple', 'green', [$layoutId]);

        static::assertTrue($result['created']);
        static::assertSame(
            ['apple', 'Sale', 'Säle', 'sale'],
            array_column($this->labelManager->loadLabels(), 'name'),
        );
        static::assertCount(3, array_unique([$sale['id'], $lowerSale['id'], $accentedSale['id']]));
    }

    #[TestDox('changes the name and the colour of a label and keeps its layouts')]
    public function testUpdateChangesNameAndColor(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $label = $this->labelManager->createLabel('Legal', 'grey');
        $this->labelManager->assignLabel($label['id'], [$layoutId]);

        $updated = $this->labelManager->updateLabel($label['id'], ' Law ', 'purple');

        static::assertSame(['id' => $label['id'], 'name' => 'Law', 'color' => 'purple'], $updated);
        static::assertSame([[...$updated, 'itemCount' => 1]], $this->labelManager->loadLabels());
    }

    #[TestDox('changes only the colour when the name stays the same')]
    public function testUpdateKeepsItsOwnName(): void
    {
        $label = $this->labelManager->createLabel('Legal', 'grey');

        static::assertSame('red', $this->labelManager->updateLabel($label['id'], 'Legal', 'red')['color']);
    }

    #[TestDox('does not rename a label to the name of another label')]
    public function testUpdateRejectsTheNameOfAnotherLabel(): void
    {
        $this->labelManager->createLabel('Legal', 'grey');
        $label = $this->labelManager->createLabel('Autumn 2026', 'orange');

        $this->expectExceptionObject(ContentSystemException::layoutLabelNameNotUnique('Legal'));
        $this->labelManager->updateLabel($label['id'], 'Legal', 'orange');
    }

    #[TestDox('reports a label that does not exist on update, delete, assign and unassign')]
    public function testUnknownLabelIsNotFound(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $labelId = Uuid::randomHex();

        foreach ([
            fn (): array => $this->labelManager->updateLabel($labelId, 'Legal', 'grey'),
            fn () => $this->labelManager->deleteLabel($labelId),
            fn (): array => $this->labelManager->assignLabel($labelId, [$layoutId]),
            fn (): array => $this->labelManager->unassignLabel($labelId, [$layoutId]),
        ] as $action) {
            try {
                $action();
                static::fail('The unknown label was accepted.');
            } catch (ContentSystemException $exception) {
                static::assertSame(ContentSystemException::LAYOUT_LABEL_NOT_FOUND, $exception->getErrorCode());
            }
        }

        static::assertSame([], $this->labelManager->loadLabels());
    }

    #[Group('spec:ES-MANAGE-017')]
    #[TestDox('creates a label while adding it to a layout, which keeps the labels it has')]
    public function testCreatesALabelWhileAddingItToALayout(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->labelManager->createLabel('Autumn 2026', 'orange');
        $legal = $this->labelManager->createLabel('Legal', 'grey');
        $this->labelManager->assignLabel($legal['id'], [$layoutId]);

        $result = $this->labelManager->createAndAssignLabel('Summer', 'yellow', [$layoutId]);

        static::assertTrue($result['created']);
        static::assertSame(['name' => 'Summer', 'color' => 'yellow'], ['name' => $result['label']['name'], 'color' => $result['label']['color']]);
        static::assertSame(['assigned' => 1, 'notAssigned' => 0], ['assigned' => $result['assigned'], 'notAssigned' => $result['notAssigned']]);
        static::assertSame(['Legal', 'Summer'], $this->getLabelNamesOfLayout($layoutId));
        static::assertSame(['Autumn 2026', 'Legal', 'Summer'], array_column($this->labelManager->loadLabels(), 'name'));
    }

    #[TestDox('adds the label that has the name already instead of creating a second one, and keeps its colour')]
    public function testCreateWhileAddingUsesTheLabelThatHasTheName(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $legal = $this->labelManager->createLabel('Legal', 'grey');

        $result = $this->labelManager->createAndAssignLabel(' Legal ', 'red', [$layoutId]);

        static::assertFalse($result['created']);
        static::assertSame($legal, $result['label']);
        static::assertSame([[...$legal, 'itemCount' => 1]], $this->labelManager->loadLabels());
    }

    #[Group('spec:ES-MANAGE-018')]
    #[TestDox('adds a label to more than one layout')]
    public function testAddsALabelToMoreThanOneLayout(): void
    {
        $colourFamilyId = $this->fixtures->createLayout('Colour family', 'landing_page');
        $inspirationId = $this->fixtures->createLayout('Inspiration', 'landing_page');
        $legal = $this->labelManager->createLabel('Legal', 'grey');

        $result = $this->labelManager->assignLabel($legal['id'], [$colourFamilyId, $inspirationId]);

        static::assertSame(['label' => $legal, 'created' => false, 'assigned' => 2, 'notAssigned' => 0, 'notAssignedLayoutIds' => []], $result);
        static::assertSame(['Legal'], $this->getLabelNamesOfLayout($colourFamilyId));
        static::assertSame(['Legal'], $this->getLabelNamesOfLayout($inspirationId));
    }

    #[TestDox('counts a layout that does not exist any more as one that did not get the label, and still labels the others')]
    public function testAssignCountsTheLayoutsThatDidNotGetTheLabel(): void
    {
        $colourFamilyId = $this->fixtures->createLayout('Colour family', 'landing_page');
        $communityId = $this->fixtures->createLayout('Community', 'landing_page');
        static::getContainer()->get(Connection::class)->delete('content_layout', ['id' => Uuid::fromHexToBytes($communityId)]);
        $legal = $this->labelManager->createLabel('Legal', 'grey');

        $result = $this->labelManager->assignLabel($legal['id'], [$colourFamilyId, $communityId]);

        static::assertSame(['label' => $legal, 'created' => false, 'assigned' => 1, 'notAssigned' => 1, 'notAssignedLayoutIds' => [$communityId]], $result);
        static::assertSame(['Legal'], $this->getLabelNamesOfLayout($colourFamilyId));
    }

    #[TestDox('counts a layout that has the label already as one that got it, and gives it the label only once')]
    public function testAssignIsIdempotent(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $legal = $this->labelManager->createLabel('Legal', 'grey');
        $this->labelManager->assignLabel($legal['id'], [$layoutId]);

        $result = $this->labelManager->assignLabel($legal['id'], [$layoutId]);

        static::assertSame(1, $result['assigned']);
        static::assertSame([[...$legal, 'itemCount' => 1]], $this->labelManager->loadLabels());
    }

    #[TestDox('removes a label from the given layouts only, and counts a layout that does not exist')]
    public function testUnassignRemovesTheLabelFromTheGivenLayouts(): void
    {
        $summerSaleId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $imprintId = $this->fixtures->createLayout('Imprint', 'landing_page');
        $unknownId = Uuid::randomHex();
        $legal = $this->labelManager->createLabel('Legal', 'grey');
        $autumn = $this->labelManager->createLabel('Autumn 2026', 'orange');
        $this->labelManager->assignLabel($legal['id'], [$summerSaleId, $imprintId]);
        $this->labelManager->assignLabel($autumn['id'], [$summerSaleId]);

        $result = $this->labelManager->unassignLabel($legal['id'], [$summerSaleId, $unknownId]);

        static::assertSame(['unassigned' => 1, 'notUnassigned' => 1, 'notUnassignedLayoutIds' => [$unknownId]], $result);
        static::assertSame(['Autumn 2026'], $this->getLabelNamesOfLayout($summerSaleId));
        static::assertSame(['Legal'], $this->getLabelNamesOfLayout($imprintId));
    }

    #[Group('spec:ES-MANAGE-019')]
    #[TestDox('removes a deleted label from every layout that has it, and keeps the layouts and their other labels')]
    public function testDeleteRemovesTheLabelFromAllLayouts(): void
    {
        $layoutIds = array_map(fn (int $number): string => $this->fixtures->createLayout('Page ' . $number, 'landing_page'), range(1, 4));
        $autumn = $this->labelManager->createLabel('Autumn 2026', 'orange');
        $legal = $this->labelManager->createLabel('Legal', 'grey');
        $this->labelManager->assignLabel($autumn['id'], $layoutIds);
        $this->labelManager->assignLabel($legal['id'], [$layoutIds[0]]);

        $this->labelManager->deleteLabel($autumn['id']);

        static::assertSame([[...$legal, 'itemCount' => 1]], $this->labelManager->loadLabels());
        static::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM `content_layout_label_mapping` WHERE `content_layout_label_id` = ?', [Uuid::fromHexToBytes($autumn['id'])]));
        static::assertSame(4, (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM `content_layout` WHERE `id` IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($layoutIds)],
            ['ids' => ArrayParameterType::BINARY],
        ));
    }

    #[TestDox('removes the labels of a deleted layout from the list')]
    public function testDeletedLayoutLosesItsLabels(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $legal = $this->labelManager->createLabel('Legal', 'grey');
        $this->labelManager->assignLabel($legal['id'], [$layoutId]);

        $this->getRepository('content_layout.repository')->delete([['id' => $layoutId]], Context::createDefaultContext());

        static::assertSame([[...$legal, 'itemCount' => 0]], $this->labelManager->loadLabels());
    }

    #[Group('spec:ES-MANAGE-036')]
    #[TestDox('keeps the labels of the Overview apart from the tags of products')]
    public function testLabelsAreNotTheTagsOfProducts(): void
    {
        $productTagId = Uuid::randomHex();
        $productIds = [$this->createProductWithTag($productTagId), $this->createProductWithTag($productTagId)];
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');

        static::assertNotContains('Sale', array_column($this->labelManager->loadLabels(), 'name'));

        $result = $this->labelManager->createAndAssignLabel('Sale', 'red', [$layoutId]);
        $sale = $result['label'];
        static::assertTrue($result['created']);
        static::assertSame(['Sale'], $this->getLabelNamesOfLayout($layoutId));

        $this->labelManager->deleteLabel($sale['id']);

        static::assertSame([], $this->getLabelNamesOfLayout($layoutId));
        $connection = static::getContainer()->get(Connection::class);
        static::assertSame('Sale', $connection->fetchOne('SELECT `name` FROM `tag` WHERE `id` = ?', [Uuid::fromHexToBytes($productTagId)]));
        static::assertSame(\count($productIds), (int) $connection->fetchOne('SELECT COUNT(*) FROM `product_tag` WHERE `tag_id` = ?', [Uuid::fromHexToBytes($productTagId)]));
    }

    /**
     * @return list<string> the names of the labels that the layout has, by name
     */
    private function getLabelNamesOfLayout(string $layoutId): array
    {
        return array_values(array_map('strval', static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT `label`.`name` FROM `content_layout_label` `label`
             INNER JOIN `content_layout_label_mapping` `mapping` ON `mapping`.`content_layout_label_id` = `label`.`id`
             WHERE `mapping`.`content_layout_id` = ?
             ORDER BY `label`.`name`',
            [Uuid::fromHexToBytes($layoutId)],
        )));
    }

    private function createProductWithTag(string $tagId): string
    {
        $id = Uuid::randomHex();

        $this->getRepository('product.repository')->create([[
            'id' => $id,
            'productNumber' => $id,
            'name' => 'Easel',
            'stock' => 1,
            'tax' => ['name' => 'Standard rate', 'taxRate' => 19],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false]],
            'tags' => [['id' => $tagId, 'name' => 'Sale']],
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return EntityRepository<EntityCollection<Entity>>
     */
    private function getRepository(string $serviceId): EntityRepository
    {
        $repository = static::getContainer()->get($serviceId);
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
