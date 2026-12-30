<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Migration\Baseline;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class BaselineLocator
{
    public const DIRECTORY = 'Baseline';

    /**
     * The first major version a baseline exists for
     */
    public const FIRST_BASELINE_MAJOR = 8;

    /**
     * Finds for every bundle its newest complete baseline that is not newer than the given major version.
     *
     * Baselines are looked up next to the versioned migration directories of the bundles: the migrations in
     * `<bundle>/Migration/V6_7` belong to the baselines in `<bundle>/Migration/Baseline/V6_<major>`. The order of
     * the given directories is kept, so the baseline of the core comes first. A bundle without a baseline is
     * created by its migrations, like before.
     *
     * @param iterable<string> $migrationDirectories
     *
     * @return list<Baseline>
     */
    public function locate(iterable $migrationDirectories, int $major): array
    {
        $bundleDirectories = [];
        foreach ($migrationDirectories as $directory) {
            $bundleDirectories[\dirname($directory)] = true;
        }

        $baselines = [];
        foreach (array_keys($bundleDirectories) as $bundleDirectory) {
            for ($candidate = $major; $candidate >= self::FIRST_BASELINE_MAJOR; --$candidate) {
                $baseline = new Baseline(\sprintf('%s/%s/V6_%d', $bundleDirectory, self::DIRECTORY, $candidate));

                if ($baseline->isComplete()) {
                    $baselines[] = $baseline;

                    break;
                }
            }
        }

        return $baselines;
    }
}
