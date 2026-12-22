<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesMigrationGenerator;
use Shopware\Core\DevOps\Tax\GeneratedDefaultTaxRatesMigration;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(DefaultTaxRatesMigrationGenerator::class)]
#[CoversClass(TaxException::class)]
#[CoversClass(GeneratedDefaultTaxRatesMigration::class)]
class DefaultTaxRatesMigrationGeneratorTest extends TestCase
{
    private const BASE = [
        'DE' => ['standard_rate' => 19, 'reduced_rate' => 7],
        'FI' => ['standard_rate' => 25.5, 'reduced_rate' => 13.5, 'reduced_rate_2' => 10, 'publishedReducedRates' => [13.5, 10]],
    ];

    public function testNoChangeGeneratesNothing(): void
    {
        static::assertNull($this->generate(self::BASE, self::BASE));
    }

    public function testFloatSpellingOfAWholeNumberIsNoChange(): void
    {
        $working = self::BASE;
        $working['DE']['standard_rate'] = 19.0;

        static::assertNull($this->generate($working, self::BASE));
    }

    public function testStandardRateChangeGeneratesMigrationWithoutInserts(): void
    {
        $working = self::BASE;
        $working['DE']['standard_rate'] = 20;

        $generated = $this->generate($working, self::BASE);

        static::assertNotNull($generated);
        static::assertSame('Migration1800000000DefaultTaxRates', $generated->className);
        static::assertStringContainsString('\'standard_rate\' => 20,', $generated->migration);
        static::assertStringContainsString("protected function insertedRates(): array\n    {\n        return [];\n    }", $generated->migration);
        static::assertStringContainsString("protected function insertedUpcoming(): array\n    {\n        return [];\n    }", $generated->migration);
    }

    public function testNewCountryIsInserted(): void
    {
        $working = self::BASE;
        $working['AT'] = ['standard_rate' => 20, 'reduced_rate' => 10];

        $generated = $this->generate($working, self::BASE);

        static::assertNotNull($generated);
        $inserted = $this->section($generated->migration, 'insertedRates');
        static::assertStringContainsString('\'AT\' => [', $inserted);
        static::assertStringNotContainsString('\'DE\'', $inserted);
        static::assertStringContainsString('\'DE\' => [', $this->section($generated->migration, 'rates'));
    }

    public function testNewGroupOfAnExistingCountryIsInsertedAlone(): void
    {
        $working = self::BASE;
        $working['DE']['reduced_rate_2'] = 5;

        $generated = $this->generate($working, self::BASE);

        static::assertNotNull($generated);
        $inserted = $this->section($generated->migration, 'insertedRates');
        static::assertStringContainsString('\'reduced_rate_2\' => 5,', $inserted);
        static::assertStringNotContainsString('\'standard_rate\'', $inserted);
    }

    public function testNewUpcomingEntryIsInsertedAndAllUpcomingEntriesAreInlined(): void
    {
        $base = self::BASE;
        $base['FI']['upcoming'] = [['activeFrom' => '2027-01-01', 'standard_rate' => 26]];
        $working = $base;
        $working['FI']['upcoming'][] = ['activeFrom' => '2028-01-01', 'standard_rate' => 26.5];

        $generated = $this->generate($working, $base);

        static::assertNotNull($generated);
        $inserted = $this->section($generated->migration, 'insertedUpcoming');
        static::assertStringContainsString('\'2028-01-01\'', $inserted);
        static::assertStringNotContainsString('\'2027-01-01\'', $inserted);
        $upcoming = $this->section($generated->migration, 'upcoming');
        static::assertStringContainsString('\'2027-01-01\'', $upcoming);
        static::assertStringContainsString('\'2028-01-01\'', $upcoming);
    }

    public function testAmendedUpcomingRateOfAKnownEntryIsNotInserted(): void
    {
        $base = self::BASE;
        $base['FI']['upcoming'] = [['activeFrom' => '2027-01-01', 'standard_rate' => 26]];
        $working = $base;
        $working['FI']['upcoming'][0]['standard_rate'] = 27;

        $generated = $this->generate($working, $base);

        static::assertNotNull($generated);
        static::assertStringContainsString('\'standard_rate\' => 27,', $this->section($generated->migration, 'upcoming'));
        static::assertStringContainsString('return [];', $this->section($generated->migration, 'insertedUpcoming'));
    }

    public function testRemovedEntriesEmitNoInsert(): void
    {
        $base = self::BASE;
        $base['FI']['upcoming'] = [['activeFrom' => '2027-01-01', 'standard_rate' => 26]];
        $working = self::BASE;
        unset($working['DE']['reduced_rate']);

        $generated = $this->generate($working, $base);

        static::assertNotNull($generated);
        static::assertStringContainsString('return [];', $this->section($generated->migration, 'insertedRates'));
        static::assertStringContainsString('return [];', $this->section($generated->migration, 'insertedUpcoming'));
        static::assertStringContainsString('return [];', $this->section($generated->migration, 'upcoming'));
    }

    public function testPublishedReducedRatesAndUnresolvedAloneGenerateNothing(): void
    {
        $working = self::BASE;
        $working['FI']['publishedReducedRates'] = [13.5, 10, 5];
        $working['FI']['publishedParkingRates'] = [14];
        $working['unresolved'] = ['FI' => ['publishedReducedRates' => [13.5, 10, 5], 'publishedParkingRates' => [14]]];

        static::assertNull($this->generate($working, self::BASE));
    }

    public function testOutputIsDeterministicAndFormatsNumbers(): void
    {
        $working = [
            'FI' => ['reduced_rate_2' => 10, 'reduced_rate' => 13.5, 'standard_rate' => 25.5, 'upcoming' => [
                ['activeFrom' => '2028-01-01', 'standard_rate' => 27.0],
                ['activeFrom' => '2027-01-01', 'reduced_rate' => 14, 'standard_rate' => 26],
            ]],
            'AT' => ['standard_rate' => 20.0],
        ];

        $generated = $this->generate($working, []);

        static::assertNotNull($generated);
        static::assertStringContainsString(<<<'PHP'
        return [
            'AT' => [
                'standard_rate' => 20,
            ],
            'FI' => [
                'standard_rate' => 25.5,
                'reduced_rate' => 13.5,
                'reduced_rate_2' => 10,
            ],
        ];
PHP, $generated->migration);
        static::assertStringContainsString(<<<'PHP'
        return [
            'FI' => [
                '2027-01-01' => [
                    'standard_rate' => 26,
                    'reduced_rate' => 14,
                ],
                '2028-01-01' => [
                    'standard_rate' => 27,
                ],
            ],
        ];
PHP, $this->section($generated->migration, 'upcoming'));
        static::assertSame($generated->migration, $this->generate($working, [])?->migration);
    }

    public function testGeneratedFilesAreValidPhpAndReferenceTheTimestamp(): void
    {
        $working = self::BASE;
        $working['DE']['standard_rate'] = 20;

        $generated = $this->generate($working, self::BASE);

        static::assertNotNull($generated);
        static::assertStringContainsString('namespace Shopware\Core\Migration\V6_6;', $generated->migration);
        static::assertStringContainsString('class Migration1800000000DefaultTaxRates extends AbstractDefaultTaxRatesMigration', $generated->migration);
        static::assertStringContainsString('return 1800000000;', $generated->migration);
        static::assertStringContainsString('class Migration1800000000DefaultTaxRatesTest extends TestCase', $generated->test);
        static::assertStringContainsString('static::assertSame(1800000000, $this->migration->getCreationTimestamp());', $generated->test);
        static::assertStringContainsString('$this->migration->update($this->connection);', $generated->test);
        static::assertStringContainsString('DELETE FROM `migration` WHERE `class` LIKE :pattern AND `creation_timestamp` > :timestamp', $generated->test);
        static::assertLessThan(strpos($generated->test, '$this->migration->update($this->connection);'), strpos($generated->test, 'DELETE FROM `migration`'));
        static::assertStringContainsString("private const RATES = [\n        'DE' => [\n            'standard_rate' => 20,\n            'reduced_rate' => 7,\n        ],", $generated->test);
        static::assertStringNotContainsString('__', str_replace(['__construct'], '', $generated->test . $generated->migration));
        foreach ([$generated->migration, $generated->test] as $code) {
            static::assertGreaterThan(0, \count(token_get_all($code, \TOKEN_PARSE)));
        }
    }

    /**
     * @param array<mixed> $working
     */
    #[DataProvider('invalidDatasets')]
    public function testInvalidWorkingDatasetFails(array $working, string $message): void
    {
        $this->expectException(TaxException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($message, '/') . '/');

        $this->generate($working, self::BASE);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidDatasets(): iterable
    {
        yield 'entry is no object' => [['DE' => 19], '"DE" is not an object'];
        yield 'missing standard rate' => [['DE' => ['reduced_rate' => 7]], 'no "standard_rate"'];
        yield 'non numeric rate' => [['DE' => ['standard_rate' => '19']], '"DE.standard_rate" is not a non-negative number'];
        yield 'negative rate' => [['DE' => ['standard_rate' => -1]], '"DE.standard_rate"'];
        yield 'non numeric reduced rate' => [['DE' => ['standard_rate' => 19, 'reduced_rate' => 'x']], '"DE.reduced_rate"'];
        yield 'malformed date' => [['DE' => ['standard_rate' => 19, 'upcoming' => [['activeFrom' => '2027-1-1', 'standard_rate' => 20]]]], '"activeFrom" of "DE.upcoming.0"'];
        yield 'impossible date' => [['DE' => ['standard_rate' => 19, 'upcoming' => [['activeFrom' => '2027-02-30', 'standard_rate' => 20]]]], '"activeFrom" of "DE.upcoming.0"'];
        yield 'missing date' => [['DE' => ['standard_rate' => 19, 'upcoming' => [['standard_rate' => 20]]]], '"activeFrom"'];
        yield 'non numeric upcoming rate' => [['DE' => ['standard_rate' => 19, 'upcoming' => [['activeFrom' => '2027-01-01', 'standard_rate' => 'x']]]], '"DE.upcoming.0.standard_rate"'];
        yield 'unknown upcoming group' => [['DE' => ['standard_rate' => 19, 'upcoming' => [['activeFrom' => '2027-01-01', 'super_reduced' => 2]]]], 'known tax group'];
        yield 'unknown entry key' => [['DE' => ['standard_rate' => 19, 'reduced_rate_3' => 5]], 'unknown keys "reduced_rate_3"'];
        yield 'duplicate upcoming entry' => [['DE' => ['standard_rate' => 19, 'upcoming' => [['activeFrom' => '2027-01-01', 'standard_rate' => 20], ['activeFrom' => '2027-01-01', 'standard_rate' => 21]]]], 'more than once for 2027-01-01'];
        yield 'upcoming is no list' => [['DE' => ['standard_rate' => 19, 'upcoming' => 'soon']], '"upcoming" of "DE"'];
    }

    /**
     * @param array<mixed> $working
     * @param array<mixed> $base
     */
    private function generate(array $working, array $base): ?GeneratedDefaultTaxRatesMigration
    {
        return (new DefaultTaxRatesMigrationGenerator())->generate($working, $base, 1800000000);
    }

    /**
     * Body of the given method of the generated migration.
     */
    private function section(string $migration, string $method): string
    {
        static::assertSame(1, preg_match('/function ' . $method . '\(\): array\n    \{\n(.*?)\n    \}/s', $migration, $matches), $method);

        return $matches[1];
    }
}
