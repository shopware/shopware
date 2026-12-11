<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Content\MeasurementSystem\MeasurementUnits;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleCollection;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleEntity;
use Shopware\Core\System\Tax\TaxCollection;
use Shopware\Core\System\Tax\TaxEntity;
use Shopware\Core\Test\Generator;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SalesChannelContext::class)]
class SalesChannelContextTest extends TestCase
{
    protected function tearDown(): void
    {
        // reset field visibility, see `testGetTokenIsNotAccessibleFromTwigRenderingContext()` test
        FieldVisibility::$isInTwigRenderingContext = false;
    }

    public function testGetRuleIdsByAreas(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $idA = Uuid::randomHex();
        $idB = Uuid::randomHex();
        $idC = Uuid::randomHex();
        $idD = Uuid::randomHex();

        $areaRuleIds = [
            'a' => [$idA, $idB],
            'b' => [$idA, $idC, $idD],
            'c' => [$idB],
            'd' => [$idC],
        ];

        $salesChannelContext->setAreaRuleIds($areaRuleIds);

        static::assertSame($areaRuleIds, $salesChannelContext->getAreaRuleIds());

        static::assertSame([$idA, $idB], $salesChannelContext->getRuleIdsByAreas(['a']));
        static::assertSame([$idA, $idB, $idC, $idD], $salesChannelContext->getRuleIdsByAreas(['a', 'b']));
        static::assertSame([$idA, $idB], $salesChannelContext->getRuleIdsByAreas(['a', 'c']));
        static::assertSame([$idC], $salesChannelContext->getRuleIdsByAreas(['d']));
        static::assertSame([], $salesChannelContext->getRuleIdsByAreas(['f']));
        static::assertSame([
            'extensions' => [],
            'system' => 'metric',
            'units' => [
                'length' => 'mm',
                'weight' => 'kg',
            ],
        ], $salesChannelContext->getMeasurementSystem()->jsonSerialize());

        $newMeasurementSystem = new MeasurementUnits(
            'imperial',
            [
                'length' => 'in',
                'weight' => 'lb',
            ]
        );

        $salesChannelContext->setMeasurementSystem($newMeasurementSystem);
        static::assertSame([
            'extensions' => [],
            'system' => 'imperial',
            'units' => [
                'length' => 'in',
                'weight' => 'lb',
            ],
        ], $salesChannelContext->getMeasurementSystem()->jsonSerialize());
    }

    public function testGetRuleIdsByAreasDeduplicatesWithinAndAcrossAreas(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();

        $idA = Uuid::randomHex();
        $idB = Uuid::randomHex();
        $idC = Uuid::randomHex();

        $salesChannelContext->setAreaRuleIds([
            // duplicate id within a single area must be collapsed
            'a' => [$idA, $idB, $idA],
            'b' => [$idB, $idC],
        ]);

        // within-area dedup, insertion order preserved
        static::assertSame([$idA, $idB], $salesChannelContext->getRuleIdsByAreas(['a']));
        // cross-area dedup ($idB appears in both areas), first-occurrence order preserved
        static::assertSame([$idA, $idB, $idC], $salesChannelContext->getRuleIdsByAreas(['a', 'b']));
        // the result is a sequentially indexed list (no gaps from dedup)
        static::assertSame([0, 1, 2], array_keys($salesChannelContext->getRuleIdsByAreas(['a', 'b'])));
    }

    public function testBuildTaxRulesUsesTheRateOfTheFirstTaxRule(): void
    {
        $firstRule = new TaxRuleEntity();
        $firstRule->setId('first-rule');
        $firstRule->setTaxRate(7.0);
        $secondRule = new TaxRuleEntity();
        $secondRule->setId('second-rule');
        $secondRule->setTaxRate(5.0);

        $context = Generator::generateSalesChannelContext(taxRules: new TaxCollection([
            $this->tax(19.0, new TaxRuleCollection([$firstRule, $secondRule])),
        ]));

        $rules = $context->buildTaxRules('tax-id');

        static::assertCount(1, $rules);
        static::assertSame(7.0, $rules->first()?->getTaxRate());
        static::assertSame(100.0, $rules->first()->getPercentage());
    }

    public function testBuildTaxRulesFallsBackToTheRateOfTheTaxWithoutTaxRule(): void
    {
        $context = Generator::generateSalesChannelContext(taxRules: new TaxCollection([
            $this->tax(19.0, new TaxRuleCollection()),
        ]));

        $rules = $context->buildTaxRules('tax-id');

        static::assertCount(1, $rules);
        static::assertSame(19.0, $rules->first()?->getTaxRate());
        static::assertSame(100.0, $rules->first()->getPercentage());
    }

    public function testBuildTaxRulesThrowsForAnUnknownTax(): void
    {
        $context = Generator::generateSalesChannelContext(taxRules: new TaxCollection([
            $this->tax(19.0, new TaxRuleCollection()),
        ]));

        $this->expectExceptionObject(SalesChannelException::taxNotFound('unknown-tax-id'));

        $context->buildTaxRules('unknown-tax-id');
    }

    public function testBuildTaxRulesThrowsForATaxWithoutLoadedTaxRules(): void
    {
        $context = Generator::generateSalesChannelContext(taxRules: new TaxCollection([$this->tax(19.0, null)]));

        $this->expectExceptionObject(SalesChannelException::taxNotFound('tax-id'));

        $context->buildTaxRules('tax-id');
    }

    public function testWithPermissions(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $permissionsBefore = $salesChannelContext->getPermissions();
        static::assertSame([], $permissionsBefore);

        $called = false;
        $salesChannelContext->withPermissions(
            [CheckoutPermissions::PERSIST_CART_ERRORS => true],
            static function (SalesChannelContext $context) use (&$called): void {
                $called = true;

                static::assertTrue($context->hasPermission(CheckoutPermissions::PERSIST_CART_ERRORS));
            },
        );

        static::assertTrue($called);
        $permissionsAfter = $salesChannelContext->getPermissions();
        static::assertSame([], $permissionsAfter);
    }

    public function testWithPermissionsWithLockedPermissions(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        $salesChannelContext->lockPermissions();
        $permissionsBefore = $salesChannelContext->getPermissions();
        static::assertSame([], $permissionsBefore);

        $called = false;
        $salesChannelContext->withPermissions(
            [CheckoutPermissions::PERSIST_CART_ERRORS => true],
            static function (SalesChannelContext $context) use (&$called): void {
                $called = true;

                static::assertCount(0, $context->getPermissions());
            },
        );

        static::assertTrue($called);
        $permissionsAfter = $salesChannelContext->getPermissions();
        static::assertSame([], $permissionsAfter);
    }

    public function testSalesChannelContextStateFunctionPassesResetsAndKeepsState(): void
    {
        $manualState = 'manual-state';
        $closureState = 'closure-state';

        $salesChannelContext = Generator::generateSalesChannelContext();
        $salesChannelContext->addState($manualState);

        static::assertTrue($salesChannelContext->hasState($manualState));
        static::assertTrue($salesChannelContext->getContext()->hasState($manualState));
        static::assertFalse($salesChannelContext->hasState($closureState));
        static::assertFalse($salesChannelContext->getContext()->hasState($closureState));

        $closureStates = $salesChannelContext->state(static function (SalesChannelContext $closureContext): array {
            return $closureContext->getStates();
        }, $closureState);

        static::assertContains($closureState, $closureStates);
        static::assertContains($manualState, $closureStates);
        static::assertTrue($salesChannelContext->hasState($manualState));
        static::assertTrue($salesChannelContext->getContext()->hasState($manualState));
        static::assertFalse($salesChannelContext->hasState($closureState));
        static::assertFalse($salesChannelContext->getContext()->hasState($closureState));
    }

    public function testGetTokenIsNotAccessibleFromTwigRenderingContext(): void
    {
        $salesChannelContext = Generator::generateSalesChannelContext();
        // outside of twig rendering context, token is accessible
        $salesChannelContext->getToken();

        // fake twig rendering context, see `\Shopware\Core\Framework\Adapter\Twig\SwTwigFunction::getAttribute()`
        FieldVisibility::$isInTwigRenderingContext = true;

        $this->expectExceptionObject(SalesChannelException::contextTokenNotAccessible());
        $salesChannelContext->getToken();
    }

    private function tax(float $rate, ?TaxRuleCollection $rules): TaxEntity
    {
        $tax = new TaxEntity();
        $tax->setId('tax-id');
        $tax->setTaxRate($rate);
        if ($rules !== null) {
            $tax->setRules($rules);
        }

        return $tax;
    }
}
