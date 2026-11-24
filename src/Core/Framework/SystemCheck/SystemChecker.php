<?php declare(strict_types=1);

namespace Shopware\Core\Framework\SystemCheck;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\Check\Category;
use Shopware\Core\Framework\SystemCheck\Check\Result;
use Shopware\Core\Framework\SystemCheck\Check\Status;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;

/**
 * @internal
 */
#[Package('framework')]
class SystemChecker
{
    /**
     * @param iterable<int, BaseCheck> $checks
     *
     * @internal
     */
    public function __construct(
        private readonly iterable $checks,
        private readonly ?SystemCheckResultStore $resultStore = null,
    ) {
    }

    /**
     * @return array<Result>
     */
    public function check(SystemCheckExecutionContext $context): array
    {
        [$allowedChecks, $disallowedChecks] = $this->groupByPermissionToRun($context);

        [$results, $executedResults] = $this->runChecksByCategory($this->groupByCategory($allowedChecks));
        $skippedChecksResults = $this->skipChecks($disallowedChecks, \sprintf('Check not allowed to run in this execution context: %s', $context->name));

        // only checks that ran are stored: a skip says nothing about the check and would overwrite its last real result
        $this->resultStore?->save($executedResults, $context);

        return array_merge($results, $skippedChecksResults);
    }

    /**
     * @param array<int, array<BaseCheck>> $categoryCheckCluster
     *
     * @return array{array<Result>, array<Result>} all results, and the results of the checks that ran
     */
    private function runChecksByCategory(array $categoryCheckCluster): array
    {
        $results = [];
        $executedResults = [];
        $shouldStop = false;

        foreach ($categoryCheckCluster as $category => $checks) {
            if ($shouldStop) {
                $results = array_merge($results, $this->skipChecks($checks, 'Check is not run due to previous failed checks.'));
                continue;
            }

            $checksResult = $this->runChecks($checks);
            $results = array_merge($results, $checksResult);
            $executedResults = array_merge($executedResults, $checksResult);
            if ($this->shouldStopRunning($checksResult, $category)) {
                $shouldStop = true;
            }
        }

        return [$results, $executedResults];
    }

    /**
     * @param array<BaseCheck> $checks
     *
     * @return array<Result>
     */
    private function runChecks(array $checks): array
    {
        return array_map(static function (BaseCheck $check): Result {
            try {
                return $check->run();
            } catch (\Throwable $e) {
                return new Result($check->name(), Status::FAILURE, \sprintf('Failed to run the check with ERROR: %s', $e->getMessage()));
            }
        }, $checks);
    }

    /**
     * @param array<BaseCheck> $checks
     *
     * @return array<Result>
     */
    private function skipChecks(array $checks, string $message): array
    {
        return array_map(
            static fn (BaseCheck $check): Result => new Result($check->name(), Status::SKIPPED, $message),
            $checks
        );
    }

    /**
     * @param array<BaseCheck> $checks
     *
     * @return array<int, array<BaseCheck>>
     */
    private function groupByCategory(array $checks): array
    {
        $categoryCheckCluster = [];
        foreach ($checks as $check) {
            $categoryCheckCluster[$check->category()->value][] = $check;
        }
        ksort($categoryCheckCluster);

        return $categoryCheckCluster;
    }

    /**
     * having a non-healthy check in core category should stop running further checks as it would effect everything else.
     *
     * @param array<Result> $results
     */
    private function shouldStopRunning(array $results, int $category): bool
    {
        if ($category !== Category::SYSTEM->value) {
            return false;
        }

        foreach ($results as $result) {
            if (!$result->healthy) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{array<BaseCheck>, array<BaseCheck>} segregated checks by permission to run
     */
    private function groupByPermissionToRun(SystemCheckExecutionContext $context): array
    {
        $allowedChecks = [];
        $disallowedChecks = [];
        foreach ($this->checks as $check) {
            if ($check->allowedToRunIn($context)) {
                $allowedChecks[] = $check;
            } else {
                $disallowedChecks[] = $check;
            }
        }

        return [$allowedChecks, $disallowedChecks];
    }
}
