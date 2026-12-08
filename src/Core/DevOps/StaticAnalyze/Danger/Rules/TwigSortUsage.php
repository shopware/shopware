<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\StaticAnalyze\Danger\Rules;

use Danger\Context;
use Danger\Struct\File;
use Shopware\Core\Framework\Log\Package;

/**
 * Re-evaluate implementing this as a TwigStan rule once TwigStan is established in CI.
 *
 * @internal
 */
#[Package('framework')]
class TwigSortUsage
{
    public function __invoke(Context $context): void
    {
        $offenders = $context->platform->pullRequest->getFiles()
            ->filter(static function (File $file): bool {
                if ($file->status === File::STATUS_REMOVED || !str_ends_with($file->name, '.twig')) {
                    return false;
                }

                preg_match_all('/^\+(?!\+\+)(.*)$/m', $file->patch, $addedLines);

                return preg_match('/\|\s*sort\b/', implode("\n", $addedLines[1])) === 1;
            });

        if ($offenders->count() === 0) {
            return;
        }

        $files = [];
        foreach ($offenders as $file) {
            $files[] = $file->name;
        }

        $context->failure(
            'Do not use the Twig `|sort` filter. Sort data in PHP before rendering, preferably in a collection method.<br/>'
            . 'Twig comparator callbacks repeat attribute lookups and transformations for every comparison. '
            . 'Without a comparator, sorting entities compares whole objects, so IDs or metadata can determine '
            . 'the order instead of the intended field.<br/>'
            . 'Use `Collection::sortBy($compute, $flags)` to precompute single scalar sort keys once per element. '
            . 'For other ordering, add a dedicated PHP collection method. '
            . 'Preserve collection keys and stable ordering for ties.<br/>'
            . implode('<br/>', $files)
        );
    }
}
