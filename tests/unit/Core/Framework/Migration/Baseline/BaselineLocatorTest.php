<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Baseline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\Baseline;
use Shopware\Core\Framework\Migration\Baseline\BaselineLocator;

/**
 * @internal
 *
 * The fixtures contain the bundles
 *  - Core, with the baselines V6_8, V6_9 and the incomplete baseline V6_10
 *  - Storefront, with the baseline V6_8
 *  - Elasticsearch, with the incomplete baseline V6_8
 *  - Administration, without a baseline
 */
#[Package('framework')]
#[CoversClass(BaselineLocator::class)]
class BaselineLocatorTest extends TestCase
{
    private const BUNDLES = __DIR__ . '/_fixtures/bundles';

    public function testLocatesTheBaselinesOfAllBundlesInTheGivenOrder(): void
    {
        $baselines = (new BaselineLocator())->locate([
            self::BUNDLES . '/Storefront/Migration/V6_3',
            self::BUNDLES . '/Core/Migration/V6_3',
            self::BUNDLES . '/Core/Migration/V6_7',
            self::BUNDLES . '/Storefront/Migration/V6_7',
            self::BUNDLES . '/Administration/Migration/V6_7',
        ], 8);

        static::assertSame([
            self::BUNDLES . '/Storefront/Migration/Baseline/V6_8',
            self::BUNDLES . '/Core/Migration/Baseline/V6_8',
        ], $this->getDirectories($baselines));
    }

    public function testThereIsNoBaselineBeforeItsMajorVersion(): void
    {
        static::assertSame([], (new BaselineLocator())->locate([self::BUNDLES . '/Core/Migration/V6_7'], 7));
    }

    public function testEveryBundleUsesItsOwnNewestBaseline(): void
    {
        $baselines = (new BaselineLocator())->locate([
            self::BUNDLES . '/Core/Migration/V6_7',
            self::BUNDLES . '/Storefront/Migration/V6_7',
        ], 9);

        static::assertSame([
            self::BUNDLES . '/Core/Migration/Baseline/V6_9',
            self::BUNDLES . '/Storefront/Migration/Baseline/V6_8',
        ], $this->getDirectories($baselines));
    }

    public function testIncompleteBaselineIsIgnored(): void
    {
        $locator = new BaselineLocator();

        static::assertSame(
            [self::BUNDLES . '/Core/Migration/Baseline/V6_9'],
            $this->getDirectories($locator->locate([self::BUNDLES . '/Core/Migration/V6_7'], 10)),
            'The baseline V6_10 only has a schema'
        );
        static::assertSame([], $locator->locate([self::BUNDLES . '/Elasticsearch/Migration/V6_7'], 8));
    }

    public function testUsesTheNewestBaselineThatIsNotNewerThanTheVersion(): void
    {
        $baselines = (new BaselineLocator())->locate([self::BUNDLES . '/Core/Migration/V6_7'], 12);

        static::assertSame([self::BUNDLES . '/Core/Migration/Baseline/V6_9'], $this->getDirectories($baselines));
    }

    public function testNoBaselines(): void
    {
        static::assertSame([], (new BaselineLocator())->locate([], 8));
        static::assertSame([], (new BaselineLocator())->locate([self::BUNDLES . '/Administration/Migration/V6_7'], 8));
    }

    /**
     * @param list<Baseline> $baselines
     *
     * @return list<string>
     */
    private function getDirectories(array $baselines): array
    {
        return array_map(static fn (Baseline $baseline): string => $baseline->directory, $baselines);
    }
}
