<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\FeatureFlag;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Tests\Unit\Core\Framework\FeatureTest;
use Symfony\Component\Finder\Finder;

/**
 * @internal
 */
#[Package('framework')]
class IdleFeatureFlagTest extends TestCase
{
    use KernelTestBehaviour;

    final public const EXCLUDED_DIRS = [
        'Docs',
        'Core/Framework/Test/FeatureFlag',
        'Administration/Resources/public',
        'Storefront/Resources/public',
        'Storefront/Resources/app/storefront/dist',
        'node_modules',
    ];

    final public const EXCLUDE_BY_FLAG = [
        'FEATURE_NEXT_1',
        'FEATURE_NEXT_2',
        'FEATURE_NEXT_101',
        'FEATURE_NEXT_102',
        'FEATURE_NEXT_123',
        'FEATURE_NEXT_1234',
        'FEATURE_NEXT_1235',
        'FEATURE_NEXT_0000', /** @see FeatureTest */
    ];

    private static string $featureAllValue;

    public static function setUpBeforeClass(): void
    {
        self::$featureAllValue = $_SERVER['FEATURE_ALL'] ?? 'false';
    }

    public static function tearDownAfterClass(): void
    {
        $_SERVER['FEATURE_ALL'] = self::$featureAllValue;
        $_ENV['FEATURE_ALL'] = self::$featureAllValue;
    }

    protected function setUp(): void
    {
        $_SERVER['FEATURE_ALL'] = 'false';
        $_ENV['FEATURE_ALL'] = 'false';

        Feature::resetRegisteredFeatures();
        Feature::registerFeatures(self::getContainer()->getParameter('shopware.feature.flags'));
    }

    public function testNoIdleFeatureFlagsArePresent(): void
    {
        // init FeatureConfig
        $registeredFlags = array_keys(Feature::getAll());
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        $sourceDirectory = $projectDir . '/src';
        $testDirectory = $projectDir . '/tests';

        // Find the right files to check
        $finder = new Finder();
        $finder->files()
            ->in($sourceDirectory)
            ->in($testDirectory)
            ->exclude(self::EXCLUDED_DIRS)
            ->notName('/\.(png|jpe?g|gif|webp|ico|woff2?|ttf|eot|otf|mp3|mp4|pdf|zip|wasm|map)$/i');

        foreach ($finder as $file) {
            $contents = $file->getContents();
            if (!str_contains($contents, 'FEATURE_NEXT_')) {
                continue;
            }

            $regex = '/FEATURE_NEXT_[0-9]+/';
            preg_match_all($regex, $contents, $keys);
            $availableFlag = array_unique($keys[0]);

            if ($availableFlag !== []) {
                foreach ($availableFlag as $flag) {
                    if (\in_array($flag, self::EXCLUDE_BY_FLAG, true)) {
                        continue;
                    }

                    static::assertContains(
                        $flag,
                        $registeredFlags,
                        \sprintf('Found idle feature flag in: %s', $file->getPathname())
                    );
                }
            }
        }
    }
}
