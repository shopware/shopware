<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\Tax\Aggregate\TaxRule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleCollection;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleEntity;
use Shopware\Core\System\Tax\Aggregate\TaxRuleType\TaxRuleTypeEntity;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TaxRuleCollection::class)]
class TaxRuleCollectionTest extends TestCase
{
    public function testSortByTypePositionPreservesStableTiesKeysAndEntities(): void
    {
        $rules = [];
        foreach (['z' => 10, 'first' => -1, 'a' => 10] as $id => $position) {
            $type = new TaxRuleTypeEntity();
            $type->setPosition($position);
            $rule = new TaxRuleEntity();
            $rule->setId($id);
            $rule->setType($type);
            $rules[$id] = $rule;
        }
        $collection = new TaxRuleCollection($rules);

        $collection->sortByTypePosition();

        static::assertSame(['first' => $rules['first'], 'z' => $rules['z'], 'a' => $rules['a']], $collection->getElements());
    }

    public function testSortByTypePositionAcceptsEmptyAndSingleCollections(): void
    {
        $empty = new TaxRuleCollection();
        $empty->sortByTypePosition();
        static::assertSame([], $empty->getElements());

        $type = new TaxRuleTypeEntity();
        $type->setPosition(10);
        $rule = new TaxRuleEntity();
        $rule->setId('single');
        $rule->setType($type);
        $collection = new TaxRuleCollection([$rule]);

        $collection->sortByTypePosition();

        static::assertSame(['single' => $rule], $collection->getElements());
    }

    public function testLatestActivationDate(): void
    {
        $rule1 = new TaxRuleEntity();
        $rule1->setId('rule1');
        $rule1->setActiveFrom(new \DateTime('2020-01-01'));

        $rule2 = new TaxRuleEntity();
        $rule2->setId('rule2');
        $rule2->setActiveFrom(new \DateTime('2020-01-02'));

        $rule3 = new TaxRuleEntity();
        $rule3->setId('rule3');

        $collection = new TaxRuleCollection([
            $rule1,
            $rule2,
            $rule3,
        ]);

        static::assertSame(
            $rule2,
            $collection->latestActivationDate()
        );
    }

    public function testLatestActivationDatePrefersDatedRuleOverUndatedRuleInEitherOrder(): void
    {
        $undated = new TaxRuleEntity();
        $undated->setId('undated');

        $dated = new TaxRuleEntity();
        $dated->setId('dated');
        $dated->setActiveFrom(new \DateTime('2020-01-01'));

        static::assertSame($dated, (new TaxRuleCollection([$undated, $dated]))->latestActivationDate());
        static::assertSame($dated, (new TaxRuleCollection([$dated, $undated]))->latestActivationDate());
    }

    public function testHighestTypePosition(): void
    {
        $rule1 = new TaxRuleEntity();
        $rule1->setId('rule1');
        $rule1->setType((new TaxRuleTypeEntity())->assign(['position' => 2]));

        $rule2 = new TaxRuleEntity();
        $rule2->setId('rule2');
        $rule2->setType((new TaxRuleTypeEntity())->assign(['position' => 1]));

        $collection = new TaxRuleCollection([
            $rule1,
            $rule2,
        ]);

        static::assertSame(
            $rule2,
            $collection->highestTypePosition()
        );
    }

    public function testFilterByTypePosition(): void
    {
        $rule1 = new TaxRuleEntity();
        $rule1->setId('rule1');
        $rule1->setType((new TaxRuleTypeEntity())->assign(['position' => 2]));

        $rule2 = new TaxRuleEntity();
        $rule2->setId('rule2');
        $rule2->setType((new TaxRuleTypeEntity())->assign(['position' => 1]));

        $rule3 = new TaxRuleEntity();
        $rule3->setId('rule3');
        $rule3->setType((new TaxRuleTypeEntity())->assign(['position' => 2]));

        $collection = new TaxRuleCollection([
            $rule1,
            $rule2,
            $rule3,
        ]);

        static::assertSame(
            ['rule1', 'rule3'],
            \array_values($collection->filterByTypePosition(2)->getIds())
        );
    }
}
