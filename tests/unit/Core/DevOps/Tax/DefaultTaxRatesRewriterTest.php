<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesRewrite;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesRewriter;
use Shopware\Core\DevOps\Tax\Source\PublishedCountryRates;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(DefaultTaxRatesRewriter::class)]
#[CoversClass(DefaultTaxRatesRewrite::class)]
class DefaultTaxRatesRewriterTest extends TestCase
{
    private const DATE = '2026-12-22';

    private DefaultTaxRatesRewriter $rewriter;

    protected function setUp(): void
    {
        $this->rewriter = new DefaultTaxRatesRewriter();
    }

    public function testMapsThePublishedStandardRate(): void
    {
        $rewrite = $this->rewrite(
            ['FI' => ['standard_rate' => 24, 'reduced_rate' => 14, 'reduced_rate_2' => 10, 'publishedReducedRates' => [10, 14]], 'unresolved' => []],
            ['FI' => new PublishedCountryRates('FI', 25.5, [10, 14])]
        );

        static::assertSame(25.5, $rewrite->dataset['FI']['standard_rate']);
        static::assertSame(['FI: standard rate 24 -> 25.5'], $rewrite->changes);
    }

    public function testNeverWritesAReducedSlot(): void
    {
        $rewrite = $this->rewrite(
            ['SK' => ['standard_rate' => 23, 'reduced_rate' => 10, 'reduced_rate_2' => 5, 'publishedReducedRates' => [5, 10]], 'unresolved' => []],
            ['SK' => new PublishedCountryRates('SK', 23, [5, 19])]
        );

        static::assertSame(10, $rewrite->dataset['SK']['reduced_rate'], 'mapping by order would have moved it to 19');
        static::assertSame(5, $rewrite->dataset['SK']['reduced_rate_2']);
        static::assertSame([5, 10], $rewrite->dataset['SK']['publishedReducedRates'], 'the codeowner moves the published set');
    }

    public function testReplacesTheUpcomingStandardRatesByThePublishedOnes(): void
    {
        $rewrite = $this->rewrite(
            ['FI' => [
                'standard_rate' => 25.5,
                'publishedReducedRates' => [],
                'upcoming' => [
                    ['activeFrom' => '2027-01-01', 'standard_rate' => 26],
                    ['activeFrom' => '2027-07-01', 'standard_rate' => 27],
                ],
            ], 'unresolved' => []],
            ['FI' => new PublishedCountryRates('FI', 25.5, [], upcomingStandard: ['2027-01-01' => 26, '2027-04-01' => 24])]
        );

        static::assertSame(
            [['activeFrom' => '2027-01-01', 'standard_rate' => 26], ['activeFrom' => '2027-04-01', 'standard_rate' => 24]],
            $rewrite->dataset['FI']['upcoming']
        );
        static::assertSame([
            'FI: upcoming standard rate 24 from 2027-04-01 added',
            'FI: upcoming standard rate 27 from 2027-07-01 removed',
        ], $rewrite->changes);
    }

    public function testRemovesAWithdrawnUpcomingStandardRate(): void
    {
        $rewrite = $this->rewrite(
            ['FI' => ['standard_rate' => 25.5, 'publishedReducedRates' => [], 'upcoming' => [['activeFrom' => '2027-01-01', 'standard_rate' => 26]]], 'unresolved' => []],
            ['FI' => new PublishedCountryRates('FI', 25.5, [])]
        );

        static::assertArrayNotHasKey('upcoming', $rewrite->dataset['FI']);
        static::assertSame(['FI: upcoming standard rate 26 from 2027-01-01 removed'], $rewrite->changes);
    }

    public function testKeepsTheReducedRatesOfAnUpcomingEntry(): void
    {
        $rewrite = $this->rewrite(
            ['FI' => [
                'standard_rate' => 25.5,
                'publishedReducedRates' => [],
                'upcoming' => [
                    ['activeFrom' => '2027-01-01', 'standard_rate' => 26, 'reduced_rate' => 14],
                    ['activeFrom' => '2027-07-01', 'reduced_rate_2' => 9, 'standard_rate' => 27],
                ],
            ], 'unresolved' => []],
            ['FI' => new PublishedCountryRates('FI', 25.5, [], upcomingStandard: ['2027-01-01' => 26.5])]
        );

        static::assertSame(
            [
                ['activeFrom' => '2027-01-01', 'standard_rate' => 26.5, 'reduced_rate' => 14],
                ['activeFrom' => '2027-07-01', 'reduced_rate_2' => 9],
            ],
            $rewrite->dataset['FI']['upcoming']
        );
    }

    public function testKeepsAnUnchangedUpcomingStandardRateWithoutReportingIt(): void
    {
        $rewrite = $this->rewrite(
            ['FI' => ['standard_rate' => 25.5, 'publishedReducedRates' => [], 'upcoming' => [['activeFrom' => '2027-01-01', 'standard_rate' => 26]]], 'unresolved' => []],
            ['FI' => new PublishedCountryRates('FI', 25.5, [], upcomingStandard: ['2027-01-01' => 26])]
        );

        static::assertSame([['activeFrom' => '2027-01-01', 'standard_rate' => 26]], $rewrite->dataset['FI']['upcoming']);
        static::assertSame([], $rewrite->changes);
    }

    public function testMovesAnEntryThatIsDueIntoTheCurrentRates(): void
    {
        $rewrite = $this->rewrite(
            ['FI' => [
                'standard_rate' => 25.5,
                'reduced_rate' => 13.5,
                'reduced_rate_2' => 10,
                'publishedReducedRates' => [10, 14],
                'upcoming' => [
                    ['activeFrom' => self::DATE, 'standard_rate' => 26, 'reduced_rate' => 14],
                    ['activeFrom' => '2027-01-01', 'reduced_rate_2' => 9],
                ],
            ], 'unresolved' => []],
            ['FI' => new PublishedCountryRates('FI', 26, [10, 14])]
        );

        static::assertSame(
            [
                'standard_rate' => 26,
                'reduced_rate' => 14,
                'reduced_rate_2' => 10,
                'publishedReducedRates' => [10, 14],
                'upcoming' => [['activeFrom' => '2027-01-01', 'reduced_rate_2' => 9]],
            ],
            $rewrite->dataset['FI']
        );
        static::assertSame(['FI: upcoming rates of 2026-12-22 are current now'], $rewrite->changes);
    }

    public function testMovesAPastEntryWhoseReducedRateIsTheOnlyChange(): void
    {
        $rewrite = $this->rewrite(
            ['DE' => ['standard_rate' => 19, 'reduced_rate' => 7, 'upcoming' => [['activeFrom' => '2026-07-01', 'reduced_rate' => 5]]], 'unresolved' => []],
            ['DE' => new PublishedCountryRates('DE', 19, [5])]
        );

        static::assertSame(['standard_rate' => 19, 'reduced_rate' => 5], $rewrite->dataset['DE']);
    }

    public function testEqualPublishedReducedRatesResolveTheCountry(): void
    {
        $rewrite = $this->rewrite(
            ['DE' => ['standard_rate' => 19, 'reduced_rate' => 7, 'publishedReducedRates' => [7]], 'unresolved' => ['DE' => ['publishedReducedRates' => [5, 7]]]],
            ['DE' => new PublishedCountryRates('DE', 19, [7])]
        );

        static::assertSame([], $rewrite->dataset['unresolved']);
        static::assertSame(['DE: published rates are classified again'], $rewrite->changes);
    }

    public function testComparesThePublishedSetsIgnoringOrderAndNumberType(): void
    {
        $rewrite = $this->rewrite(
            ['FI' => ['standard_rate' => 25.5, 'publishedReducedRates' => [13.5, 10.0]], 'unresolved' => []],
            ['FI' => new PublishedCountryRates('FI', 25.5, [10, 13.5])]
        );

        static::assertSame([], $rewrite->dataset['unresolved']);
        static::assertSame([], $rewrite->changes);
    }

    public function testDifferentPublishedReducedRatesAreUnresolved(): void
    {
        $rewrite = $this->rewrite(
            ['LT' => ['standard_rate' => 21, 'reduced_rate' => 9, 'reduced_rate_2' => 5, 'publishedReducedRates' => [5, 9]], 'unresolved' => []],
            ['LT' => new PublishedCountryRates('LT', 21, [5, 12])]
        );

        static::assertSame(['LT' => ['publishedReducedRates' => [5, 12]]], $rewrite->dataset['unresolved']);
        static::assertSame(['LT: published reduced rates [5, 12] and parking rates [] need to be classified'], $rewrite->changes);
    }

    public function testACountryWithoutRecordedReducedRatesIsUnresolved(): void
    {
        $rewrite = $this->rewrite(
            ['DE' => ['standard_rate' => 19, 'reduced_rate' => 7], 'unresolved' => []],
            ['DE' => new PublishedCountryRates('DE', 19, [7])]
        );

        static::assertSame(['DE' => ['publishedReducedRates' => [7]]], $rewrite->dataset['unresolved']);
    }

    public function testACountryWithoutReducedRatesRecordsAnEmptySetAsClassified(): void
    {
        $rewrite = $this->rewrite(
            ['DK' => ['standard_rate' => 25, 'publishedReducedRates' => []], 'unresolved' => []],
            ['DK' => new PublishedCountryRates('DK', 25, [])]
        );

        static::assertSame([], $rewrite->dataset['unresolved']);
    }

    public function testAReducedRateThatIsAlsoAParkingRateDoesNotFlagByItself(): void
    {
        $rewrite = $this->rewrite(
            ['BE' => [
                'standard_rate' => 21,
                'reduced_rate' => 12,
                'reduced_rate_2' => 6,
                'publishedReducedRates' => [6, 12],
                'publishedParkingRates' => [12],
            ], 'unresolved' => ['BE' => ['publishedReducedRates' => [6, 12], 'publishedParkingRates' => [12]]]],
            ['BE' => new PublishedCountryRates('BE', 21, [6, 12], parking: [12])]
        );

        static::assertSame([], $rewrite->dataset['unresolved']);
    }

    public function testAChangedParkingSetFlagsTheCountry(): void
    {
        $rewrite = $this->rewrite(
            ['BE' => ['standard_rate' => 21, 'publishedReducedRates' => [6, 12], 'publishedParkingRates' => [12]], 'unresolved' => []],
            ['BE' => new PublishedCountryRates('BE', 21, [6, 12], parking: [12, 13])]
        );

        static::assertSame(['BE' => ['publishedReducedRates' => [6, 12], 'publishedParkingRates' => [12, 13]]], $rewrite->dataset['unresolved']);
        static::assertSame(['BE: published reduced rates [6, 12] and parking rates [12, 13] need to be classified'], $rewrite->changes);
    }

    public function testAMissingParkingSetCountsAsEmpty(): void
    {
        $unchanged = $this->rewrite(
            ['DE' => ['standard_rate' => 19, 'publishedReducedRates' => [7]], 'unresolved' => []],
            ['DE' => new PublishedCountryRates('DE', 19, [7])]
        );
        $flagged = $this->rewrite(
            ['DE' => ['standard_rate' => 19, 'publishedReducedRates' => [7]], 'unresolved' => []],
            ['DE' => new PublishedCountryRates('DE', 19, [7], parking: [5])]
        );

        static::assertSame([], $unchanged->dataset['unresolved']);
        static::assertSame(['DE' => ['publishedReducedRates' => [7], 'publishedParkingRates' => [5]]], $flagged->dataset['unresolved']);
    }

    public function testAChangedReducedSetFlagsACountryWhoseParkingSetIsUnchanged(): void
    {
        $rewrite = $this->rewrite(
            ['BE' => ['standard_rate' => 21, 'publishedReducedRates' => [6, 12], 'publishedParkingRates' => [12]], 'unresolved' => []],
            ['BE' => new PublishedCountryRates('BE', 21, [5, 12], parking: [12])]
        );

        static::assertSame(['BE' => ['publishedReducedRates' => [5, 12], 'publishedParkingRates' => [12]]], $rewrite->dataset['unresolved']);
    }

    public function testAnUnresolvedCountryStillGetsItsStandardRate(): void
    {
        $rewrite = $this->rewrite(
            ['LT' => ['standard_rate' => 21, 'reduced_rate' => 9, 'publishedReducedRates' => [9]], 'unresolved' => []],
            ['LT' => new PublishedCountryRates('LT', 22, [5])]
        );

        static::assertSame(22, $rewrite->dataset['LT']['standard_rate']);
        static::assertSame(9, $rewrite->dataset['LT']['reduced_rate']);
        static::assertSame(['LT' => ['publishedReducedRates' => [5]]], $rewrite->dataset['unresolved']);
    }

    public function testDoesNotReportAnUnresolvedCountryAgainWhenItIsAlreadyRecorded(): void
    {
        $rewrite = $this->rewrite(
            ['LT' => ['standard_rate' => 21, 'publishedReducedRates' => [9]], 'unresolved' => ['LT' => ['publishedReducedRates' => [5]]]],
            ['LT' => new PublishedCountryRates('LT', 21, [5])]
        );

        static::assertSame([], $rewrite->changes);
    }

    public function testLeavesCountriesWithoutPublishedRatesAlone(): void
    {
        $rewrite = $this->rewrite(
            ['CH' => ['standard_rate' => 8.1, 'reduced_rate' => 2.6], 'DE' => ['standard_rate' => 19, 'publishedReducedRates' => []], 'unresolved' => []],
            ['DE' => new PublishedCountryRates('DE', 19, []), 'FR' => new PublishedCountryRates('FR', 20, [5.5])]
        );

        static::assertSame(['standard_rate' => 8.1, 'reduced_rate' => 2.6], $rewrite->dataset['CH']);
        static::assertSame(['CH', 'DE', 'unresolved'], array_keys($rewrite->dataset), 'a published country the dataset does not hold is not added');
    }

    public function testSortsTheCountriesAndTheUnresolvedCountriesAndKeepsUnresolvedLast(): void
    {
        $rewrite = $this->rewrite(
            ['unresolved' => ['SE' => ['publishedReducedRates' => [6]]], 'SE' => ['standard_rate' => 25], 'DE' => ['standard_rate' => 19]],
            [
                'SE' => new PublishedCountryRates('SE', 25, [6, 12]),
                'DE' => new PublishedCountryRates('DE', 19, [7]),
            ]
        );

        static::assertSame(['DE', 'SE', 'unresolved'], array_keys($rewrite->dataset));
        static::assertSame(['DE', 'SE'], array_keys($rewrite->dataset['unresolved']));
    }

    public function testEncodesTheDatasetLikeTheCommittedFile(): void
    {
        $encoded = $this->rewriter->encode([
            'FI' => [
                'standard_rate' => 25.5,
                'reduced_rate' => 13.5,
                'reduced_rate_2' => 10,
                'publishedReducedRates' => [13.5, 10],
                'upcoming' => [['activeFrom' => '2027-01-01', 'standard_rate' => 26]],
            ],
            'unresolved' => [],
        ]);

        static::assertSame(<<<'JSON'
            {
                "FI": {
                    "standard_rate": 25.5,
                    "reduced_rate": 13.5,
                    "reduced_rate_2": 10,
                    "publishedReducedRates": [
                        13.5,
                        10
                    ],
                    "upcoming": [
                        {
                            "activeFrom": "2027-01-01",
                            "standard_rate": 26
                        }
                    ]
                },
                "unresolved": {}
            }

            JSON, $encoded);
    }

    public function testKeepsTheKeyOrderOfAnEntryWhateverTheInputOrder(): void
    {
        $rewrite = $this->rewrite(
            ['FI' => ['upcoming' => [['standard_rate' => 26, 'activeFrom' => '2027-01-01']], 'publishedParkingRates' => [3], 'publishedReducedRates' => [10], 'reduced_rate' => 10, 'standard_rate' => 25.5], 'unresolved' => []],
            ['FI' => new PublishedCountryRates('FI', 25.5, [10], parking: [3], upcomingStandard: ['2027-01-01' => 26])]
        );

        static::assertSame(['standard_rate', 'reduced_rate', 'publishedReducedRates', 'publishedParkingRates', 'upcoming'], array_keys($rewrite->dataset['FI']));
        static::assertSame(['activeFrom', 'standard_rate'], array_keys($rewrite->dataset['FI']['upcoming'][0]));
    }

    public function testKeepsTheUpcomingStandardRateOfASourceThatReportsNoUpcomingRates(): void
    {
        $rewrite = $this->rewrite(
            ['GB' => [
                'standard_rate' => 20,
                'publishedReducedRates' => [5],
                'upcoming' => [
                    ['activeFrom' => '2027-04-01', 'standard_rate' => 21, 'reduced_rate' => 6],
                    ['activeFrom' => '2026-04-01', 'standard_rate' => 20],
                ],
            ], 'unresolved' => []],
            ['GB' => new PublishedCountryRates('GB', 20, [5], upcomingStandard: null)]
        );

        static::assertSame([['activeFrom' => '2027-04-01', 'standard_rate' => 21, 'reduced_rate' => 6]], $rewrite->dataset['GB']['upcoming']);
        static::assertSame(['GB: upcoming rates of 2026-04-01 are current now'], $rewrite->changes);
    }

    public function testRejectsAnUpcomingEntryWithAnUnknownKey(): void
    {
        $this->expectExceptionObject(TaxException::datasetInvalid('The entry "DE.upcoming.0" has to hold a known tax group and nothing else but "activeFrom".'));

        $this->rewriteUpcoming([['activeFrom' => '2027-01-01', 'standard_rate' => 20, 'note' => 'x']]);
    }

    public function testRejectsAnUpcomingEntryWithoutATaxGroup(): void
    {
        $this->expectExceptionObject(TaxException::datasetInvalid('The entry "DE.upcoming.0" has to hold a known tax group and nothing else but "activeFrom".'));

        $this->rewriteUpcoming([['activeFrom' => '2027-01-01']]);
    }

    public function testRejectsAGroupThatIsUpcomingTwiceForOneDate(): void
    {
        $this->expectExceptionObject(TaxException::datasetInvalid('The "upcoming" of "DE" holds "standard_rate" more than once for 2027-01-01.'));

        $this->rewriteUpcoming([['activeFrom' => '2027-01-01', 'standard_rate' => 20], ['activeFrom' => '2027-01-01', 'standard_rate' => 21]]);
    }

    public function testRejectsANonNumericUpcomingRate(): void
    {
        $this->expectExceptionObject(TaxException::datasetInvalid('The rate "DE.upcoming.0.standard_rate" is not a non-negative number.'));

        $this->rewriteUpcoming([['activeFrom' => '2027-01-01', 'standard_rate' => '20']]);
    }

    public function testRejectsANonNumericPublishedReducedRate(): void
    {
        $this->expectExceptionObject(TaxException::datasetInvalid('The rate "DE.publishedReducedRates" is not a non-negative number.'));

        $this->rewrite(['DE' => ['standard_rate' => 19, 'publishedReducedRates' => ['seven']], 'unresolved' => []], ['DE' => new PublishedCountryRates('DE', 19, [7])]);
    }

    public function testRejectsANonNumericPublishedParkingRate(): void
    {
        $this->expectExceptionObject(TaxException::datasetInvalid('The rate "DE.publishedParkingRates" is not a non-negative number.'));

        $this->rewrite(['DE' => ['standard_rate' => 19, 'publishedReducedRates' => [7], 'publishedParkingRates' => [null]], 'unresolved' => []], ['DE' => new PublishedCountryRates('DE', 19, [7])]);
    }

    public function testRejectsAnEntryThatIsNotAnObject(): void
    {
        $this->expectExceptionObject(TaxException::datasetInvalid('The entry "DE" is not an object.'));

        $this->rewrite(['DE' => 19, 'unresolved' => []], []);
    }

    public function testRejectsAnUpcomingEntryWithoutADate(): void
    {
        $this->expectExceptionObject(TaxException::datasetInvalid('The "activeFrom" of "DE.upcoming.0" is not a date of the format Y-m-d.'));

        $this->rewrite(['DE' => ['standard_rate' => 19, 'upcoming' => [['standard_rate' => 20]]], 'unresolved' => []], ['DE' => new PublishedCountryRates('DE', 19, [])]);
    }

    /**
     * @param array<mixed> $dataset
     * @param array<string, PublishedCountryRates> $published
     */
    private function rewrite(array $dataset, array $published): DefaultTaxRatesRewrite
    {
        return $this->rewriter->rewrite($dataset, $published, self::DATE);
    }

    /**
     * @param array<mixed> $upcoming
     */
    private function rewriteUpcoming(array $upcoming): DefaultTaxRatesRewrite
    {
        return $this->rewrite(['DE' => ['standard_rate' => 19, 'upcoming' => $upcoming], 'unresolved' => []], ['DE' => new PublishedCountryRates('DE', 19, [])]);
    }
}
