<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Overview;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutUsageCalculator;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutUsageCalculator::class)]
class LayoutUsageCalculatorTest extends TestCase
{
    private LayoutUsageCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new LayoutUsageCalculator();
    }

    #[TestDox('counts every entity without an assignment for the default')]
    public function testEntitiesWithoutAnAssignmentUseTheDefault(): void
    {
        $usage = $this->calculator->calculate(['shop'], globalDefault: 'default', salesChannelDefaults: [], assignments: [], unitCount: 5);

        static::assertEquals(['default' => 5], $usage);
    }

    #[TestDox('counts nothing without a default and without an assignment')]
    public function testNothingIsUsedWithoutADefault(): void
    {
        $usage = $this->calculator->calculate(['shop'], globalDefault: null, salesChannelDefaults: [], assignments: [], unitCount: 5);

        static::assertEquals([], $usage);
    }

    #[TestDox('prefers an assignment for all sales channels over the default')]
    public function testAssignmentForAllSalesChannelsReplacesTheDefault(): void
    {
        $usage = $this->calculator->calculate(
            ['shop', 'b2b'],
            globalDefault: 'default',
            salesChannelDefaults: [],
            assignments: [$this->createAssignment('easel', 'wide')],
            unitCount: 3,
        );

        static::assertEquals(['wide' => 1, 'default' => 2], $usage);
    }

    #[TestDox('prefers the assignment of a sales channel over the assignment for all sales channels, and counts the entity for both')]
    public function testAssignmentOfASalesChannelReplacesTheAssignmentForAllOnlyThere(): void
    {
        $usage = $this->calculator->calculate(
            ['shop', 'b2b'],
            globalDefault: 'default',
            salesChannelDefaults: [],
            assignments: [
                $this->createAssignment('easel', 'wide'),
                $this->createAssignment('easel', 'compact', salesChannelId: 'b2b'),
            ],
            unitCount: 1,
        );

        static::assertEquals(['wide' => 1, 'compact' => 1], $usage);
    }

    #[TestDox('falls back to the default in the sales channels an assignment of one sales channel does not cover')]
    public function testAssignmentOfOneSalesChannelLeavesTheDefaultInTheOthers(): void
    {
        $usage = $this->calculator->calculate(
            ['shop', 'b2b'],
            globalDefault: 'default',
            salesChannelDefaults: [],
            assignments: [$this->createAssignment('easel', 'compact', salesChannelId: 'b2b')],
            unitCount: 1,
        );

        static::assertEquals(['compact' => 1, 'default' => 1], $usage);
    }

    #[TestDox('replaces the default for all sales channels by the default of a sales channel only in that sales channel')]
    public function testDefaultOfASalesChannelReplacesTheDefaultForAllOnlyThere(): void
    {
        $usage = $this->calculator->calculate(['shop', 'b2b'], globalDefault: 'default', salesChannelDefaults: ['b2b' => 'b2b-default'], assignments: [], unitCount: 4);

        static::assertEquals(['default' => 4, 'b2b-default' => 4], $usage);
    }

    #[TestDox('leaves the default for all sales channels unused when every sales channel has a default of its own')]
    public function testDefaultForAllIsUnusedWhenEverySalesChannelHasItsOwn(): void
    {
        $usage = $this->calculator->calculate(['shop', 'b2b'], globalDefault: 'default', salesChannelDefaults: ['shop' => 'other', 'b2b' => 'other'], assignments: [], unitCount: 4);

        static::assertEquals(['other' => 4], $usage);
    }

    #[TestDox('resolves no default in a sales channel whose own config value names no layout')]
    public function testEmptyDefaultOfASalesChannelDoesNotFallBackToTheDefaultForAll(): void
    {
        $usage = $this->calculator->calculate(['b2b'], globalDefault: 'default', salesChannelDefaults: ['b2b' => null], assignments: [], unitCount: 4);

        static::assertEquals([], $usage);
    }

    #[TestDox('ignores the default of a sales channel that does not exist')]
    public function testDefaultOfAnUnknownSalesChannelIsIgnored(): void
    {
        $usage = $this->calculator->calculate(['shop'], globalDefault: 'default', salesChannelDefaults: ['gone' => 'other'], assignments: [], unitCount: 2);

        static::assertEquals(['default' => 2], $usage);
    }

    #[TestDox('prefers the assignment of a variant over the assignment of its parent and counts the parent for both layouts')]
    public function testAssignmentOfAVariantReplacesTheAssignmentOfItsParent(): void
    {
        $usage = $this->calculator->calculate(
            ['shop'],
            globalDefault: 'default',
            salesChannelDefaults: [],
            assignments: [
                $this->createAssignment('easel', 'wide'),
                $this->createAssignment('easel-red', 'compact', parentId: 'easel'),
            ],
            unitCount: 1,
        );

        static::assertEquals(['wide' => 1, 'compact' => 1], $usage);
    }

    #[TestDox('prefers the assignment of the parent for a sales channel over the default when the variant is assigned in another sales channel')]
    public function testVariantFallsBackToItsParentBeforeTheDefault(): void
    {
        $usage = $this->calculator->calculate(
            ['shop', 'b2b'],
            globalDefault: 'default',
            salesChannelDefaults: [],
            assignments: [
                $this->createAssignment('easel', 'wide', salesChannelId: 'shop'),
                $this->createAssignment('easel-red', 'compact', salesChannelId: 'b2b', parentId: 'easel'),
            ],
            unitCount: 1,
        );

        static::assertEquals(['wide' => 1, 'default' => 1, 'compact' => 1], $usage);
    }

    #[TestDox('counts two assigned variants of one parent as one entity')]
    public function testVariantsOfOneParentCountOnce(): void
    {
        $usage = $this->calculator->calculate(
            ['shop'],
            globalDefault: null,
            salesChannelDefaults: [],
            assignments: [
                $this->createAssignment('easel-red', 'compact', parentId: 'easel'),
                $this->createAssignment('easel-blue', 'compact', parentId: 'easel'),
            ],
            unitCount: 1,
        );

        static::assertEquals(['compact' => 1], $usage);
    }

    #[TestDox('counts nothing in a shop without a sales channel')]
    public function testNothingIsUsedWithoutASalesChannel(): void
    {
        $usage = $this->calculator->calculate([], globalDefault: 'default', salesChannelDefaults: [], assignments: [$this->createAssignment('easel', 'wide')], unitCount: 2);

        static::assertEquals([], $usage);
    }

    /**
     * @return array{entityId: string, parentId: string|null, salesChannelId: string|null, layoutId: string}
     */
    private function createAssignment(string $entityId, string $layoutId, ?string $salesChannelId = null, ?string $parentId = null): array
    {
        return ['entityId' => $entityId, 'parentId' => $parentId, 'salesChannelId' => $salesChannelId, 'layoutId' => $layoutId];
    }
}
