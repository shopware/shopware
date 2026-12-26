<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\Command\SyncTaxDefaultRatesCommand;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesDatasetFile;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesRewriter;
use Shopware\Core\DevOps\Tax\MonorepoCheck;
use Shopware\Core\DevOps\Tax\Source\GovUkClient;
use Shopware\Core\DevOps\Tax\Source\GovUkResponseParser;
use Shopware\Core\DevOps\Tax\Source\TedbClient;
use Shopware\Core\DevOps\Tax\Source\TedbResponseParser;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\Framework\Util\InMemoryUtilFilesystem;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(SyncTaxDefaultRatesCommand::class)]
class SyncTaxDefaultRatesCommandTest extends TestCase
{
    private const PROJECT_DIR = '/project';

    private const COMPOSER_JSON = self::PROJECT_DIR . '/composer.json';

    private const DATASET = self::PROJECT_DIR . '/src/Core/System/Tax/default-tax-rates.json';

    private const MONOREPO = '{"name": "shopware/platform"}';

    private const DATE = '2026-12-22';

    /**
     * @var list<array{string, string}> method and body of the requests of the mock client
     */
    private array $requests = [];

    public function testRewritesTheDatasetWithThePublishedRates(): void
    {
        $filesystem = $this->createProject(<<<'JSON'
            {
                "DE": {
                    "standard_rate": 19,
                    "reduced_rate": 7,
                    "publishedReducedRates": [
                        7
                    ]
                },
                "FI": {
                    "standard_rate": 24,
                    "reduced_rate": 13.5,
                    "reduced_rate_2": 10,
                    "publishedReducedRates": [
                        13.5,
                        10
                    ]
                },
                "GB": {
                    "standard_rate": 20,
                    "reduced_rate": 5,
                    "publishedReducedRates": [
                        5
                    ]
                },
                "GR": {
                    "standard_rate": 24,
                    "reduced_rate": 13,
                    "reduced_rate_2": 6,
                    "publishedReducedRates": [
                        13,
                        6,
                        4
                    ]
                },
                "unresolved": {
                    "DE": {
                        "publishedReducedRates": [
                            5,
                            7
                        ]
                    }
                }
            }

            JSON);
        $tester = $this->createTester($filesystem);

        static::assertSame(0, $tester->execute(['--date' => self::DATE]));

        static::assertSame(<<<'JSON'
            {
                "DE": {
                    "standard_rate": 19,
                    "reduced_rate": 7,
                    "publishedReducedRates": [
                        7
                    ]
                },
                "FI": {
                    "standard_rate": 25.5,
                    "reduced_rate": 13.5,
                    "reduced_rate_2": 10,
                    "publishedReducedRates": [
                        13.5,
                        10
                    ]
                },
                "GB": {
                    "standard_rate": 20,
                    "reduced_rate": 5,
                    "publishedReducedRates": [
                        5
                    ]
                },
                "GR": {
                    "standard_rate": 24,
                    "reduced_rate": 13,
                    "reduced_rate_2": 6,
                    "publishedReducedRates": [
                        13,
                        6,
                        4
                    ]
                },
                "unresolved": {
                    "GR": {
                        "publishedReducedRates": [
                            4,
                            6,
                            13
                        ],
                        "publishedParkingRates": [
                            13
                        ]
                    }
                }
            }

            JSON, $filesystem->dumpedFiles()[self::DATASET]);
        $display = $tester->getDisplay();
        static::assertStringContainsString('FI: standard rate 24 -> 25.5', $display);
        static::assertStringContainsString('DE: published rates are classified again', $display);
        static::assertStringContainsString('GR: published reduced rates [4, 6, 13] and parking rates [13] need to be classified', $display);
        static::assertStringContainsString('Unresolved: GR', $display);
    }

    public function testAsksTedbOnceForTheMemberStatesOfTheDatasetAndGovUkForTheUnitedKingdom(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 19}, "GB": {"standard_rate": 20}, "GR": {"standard_rate": 24}, "unresolved": {}}');
        $tester = $this->createTester($filesystem);

        $tester->execute(['--date' => '2026-12-22']);

        static::assertCount(2, $this->requests);
        static::assertSame('POST', $this->requests[0][0]);
        static::assertStringContainsString('<t:memberStates><t:isoCode>DE</t:isoCode><t:isoCode>EL</t:isoCode></t:memberStates>', $this->requests[0][1]);
        static::assertStringContainsString('<t:from>2026-12-22</t:from><t:to>2027-12-22</t:to>', $this->requests[0][1]);
        static::assertSame('GET', $this->requests[1][0]);
    }

    public function testDefaultsTheDateToTodayInUtc(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 19}, "unresolved": {}}');
        $tester = $this->createTester($filesystem);

        $tester->execute([]);

        static::assertStringContainsString('<t:from>' . gmdate('Y-m-d') . '</t:from>', $this->requests[0][1]);
    }

    public function testReportsAnUnchangedDatasetAndWritesNothing(): void
    {
        $dataset = <<<'JSON'
            {
                "DE": {
                    "standard_rate": 19,
                    "reduced_rate": 7,
                    "publishedReducedRates": [
                        7
                    ]
                },
                "GB": {
                    "standard_rate": 20,
                    "reduced_rate": 5,
                    "publishedReducedRates": [
                        5
                    ]
                },
                "unresolved": {}
            }

            JSON;
        $filesystem = $this->createProject($dataset);
        $tester = $this->createTester($filesystem);

        static::assertSame(0, $tester->execute(['--date' => self::DATE]));

        static::assertStringContainsString('Dataset unchanged.', $tester->getDisplay());
        static::assertSame($dataset, $filesystem->dumpedFiles()[self::DATASET]);
    }

    public function testFailsWithoutWritingWhenTedbCannotBeRead(): void
    {
        $dataset = '{"DE": {"standard_rate": 18}, "GB": {"standard_rate": 19}, "unresolved": {}}';
        $filesystem = $this->createProject($dataset);
        $tester = $this->createTester($filesystem, tedb: new MockResponse('', ['http_code' => 503]));

        static::assertSame(1, $tester->execute(['--date' => self::DATE]));

        static::assertStringContainsString('The rates published by TEDB cannot be used: it answered with HTTP 503', $this->readDisplay($tester));
        static::assertStringContainsString('Nothing was written.', $this->readDisplay($tester));
        static::assertSame($dataset, $filesystem->dumpedFiles()[self::DATASET]);
    }

    public function testFailsWithoutWritingWhenTheStandardRateIsImplausible(): void
    {
        $dataset = '{"DE": {"standard_rate": 18}, "unresolved": {}}';
        $filesystem = $this->createProject($dataset);
        $xml = str_replace('<value>19.0</value>', '<value>190.0</value>', $this->readFixture('tedb-rates-2026-12-22.xml'));
        $tester = $this->createTester($filesystem, tedb: new MockResponse($xml));

        static::assertSame(1, $tester->execute(['--date' => self::DATE]));

        static::assertStringContainsString('outside the plausible range', $this->readDisplay($tester));
        static::assertSame($dataset, $filesystem->dumpedFiles()[self::DATASET]);
    }

    public function testFailsWithoutWritingWhenGovUkCannotBeRead(): void
    {
        $dataset = '{"DE": {"standard_rate": 18}, "GB": {"standard_rate": 19}, "unresolved": {}}';
        $filesystem = $this->createProject($dataset);
        $tester = $this->createTester($filesystem, govUk: new MockResponse('<html>maintenance</html>'));

        static::assertSame(1, $tester->execute(['--date' => self::DATE]));

        static::assertStringContainsString('The rates published by GOV.UK cannot be used: the response is not valid JSON', $this->readDisplay($tester));
        static::assertSame($dataset, $filesystem->dumpedFiles()[self::DATASET]);
    }

    public function testFailsWithoutWritingWhenTheNetworkIsDown(): void
    {
        $dataset = '{"DE": {"standard_rate": 18}, "unresolved": {}}';
        $filesystem = $this->createProject($dataset);
        $tester = $this->createTester($filesystem, tedb: new MockResponse('', ['error' => 'Could not resolve host']));

        static::assertSame(1, $tester->execute(['--date' => self::DATE]));

        static::assertStringContainsString('Could not resolve host', $this->readDisplay($tester));
        static::assertSame($dataset, $filesystem->dumpedFiles()[self::DATASET]);
    }

    public function testLeavesACountryNoSourceCoversAndSaysSo(): void
    {
        $filesystem = $this->createProject('{"CH": {"standard_rate": 8.1}, "DE": {"standard_rate": 19, "publishedReducedRates": [7]}, "unresolved": {}}');
        $tester = $this->createTester($filesystem);

        static::assertSame(0, $tester->execute(['--date' => self::DATE]));

        static::assertStringContainsString('No source publishes the rates of CH', $this->readDisplay($tester));
        static::assertStringContainsString('"standard_rate": 8.1', $filesystem->dumpedFiles()[self::DATASET]);
    }

    public function testFailsWithoutWritingWhenTheDatasetHoldsNoMemberState(): void
    {
        $dataset = '{"GB": {"standard_rate": 19}, "unresolved": {}}';
        $filesystem = $this->createProject($dataset);
        $tester = $this->createTester($filesystem);

        static::assertSame(1, $tester->execute(['--date' => self::DATE]));

        static::assertStringContainsString('the dataset holds no country it publishes a rate for', $this->readDisplay($tester));
        static::assertSame($dataset, $filesystem->dumpedFiles()[self::DATASET]);
    }

    public function testAbortsOutsideTheMonorepo(): void
    {
        $dataset = '{"DE": {"standard_rate": 18}, "unresolved": {}}';
        $filesystem = new InMemoryUtilFilesystem([self::COMPOSER_JSON => '{"name": "shopware/production"}', self::DATASET => $dataset]);
        $tester = $this->createTester($filesystem);

        static::assertSame(1, $tester->execute(['--date' => self::DATE]));

        static::assertStringContainsString('shopware/platform', $this->readDisplay($tester));
        static::assertSame([], $this->requests, 'nothing is fetched outside of the monorepo');
        static::assertSame($dataset, $filesystem->dumpedFiles()[self::DATASET]);
    }

    public function testRejectsAnInvalidDate(): void
    {
        $filesystem = $this->createProject('{"DE": {"standard_rate": 18}, "unresolved": {}}');
        $tester = $this->createTester($filesystem);

        static::assertSame(1, $tester->execute(['--date' => '2026-02-30']));

        static::assertStringContainsString('"--date" has to be a date of the format Y-m-d', $this->readDisplay($tester));
        static::assertSame([], $this->requests);
    }

    public function testMissingDatasetFails(): void
    {
        $tester = $this->createTester(new InMemoryUtilFilesystem([self::COMPOSER_JSON => self::MONOREPO]));

        $this->expectExceptionObject(TaxException::datasetNotFound('src/Core/System/Tax/default-tax-rates.json'));

        $tester->execute(['--date' => self::DATE]);
    }

    private function readDisplay(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function createProject(string $dataset): InMemoryUtilFilesystem
    {
        return new InMemoryUtilFilesystem([self::COMPOSER_JSON => self::MONOREPO, self::DATASET => $dataset]);
    }

    private function createTester(InMemoryUtilFilesystem $filesystem, ?MockResponse $tedb = null, ?MockResponse $govUk = null): CommandTester
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($tedb, $govUk): MockResponse {
            $this->requests[] = [$method, \is_string($options['body'] ?? null) ? $options['body'] : ''];

            return str_contains($url, 'gov.uk')
                ? $govUk ?? new MockResponse($this->readFixture('govuk-vat-rates-2026-12-22.json'))
                : $tedb ?? new MockResponse($this->readFixture('tedb-rates-2026-12-22.xml'));
        });

        return new CommandTester(new SyncTaxDefaultRatesCommand(
            new MonorepoCheck(self::PROJECT_DIR, $filesystem),
            new DefaultTaxRatesDatasetFile(self::PROJECT_DIR, $filesystem),
            new TedbClient($httpClient, new TedbResponseParser()),
            new GovUkClient($httpClient, new GovUkResponseParser()),
            new DefaultTaxRatesRewriter(),
        ));
    }

    private function readFixture(string $name): string
    {
        $content = file_get_contents(__DIR__ . '/../_fixtures/' . $name);
        static::assertIsString($content);

        return $content;
    }
}
