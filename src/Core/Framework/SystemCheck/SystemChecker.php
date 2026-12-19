<?php declare(strict_types=1);

namespace Shopware\Core\Framework\SystemCheck;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\Check\Category;
use Shopware\Core\Framework\SystemCheck\Check\RecordedResult;
use Shopware\Core\Framework\SystemCheck\Check\Result;
use Shopware\Core\Framework\SystemCheck\Check\Status;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;
use Shopware\Core\Framework\SystemCheck\Message\RunSystemChecks;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('framework')]
class SystemChecker
{
    /**
     * @param iterable<int, BaseCheck> $checks
     * @param list<string> $disabledChecks
     *
     * @internal
     */
    public function __construct(
        private readonly iterable $checks,
        private readonly SystemCheckResultStorage $resultStorage,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
        private readonly array $disabledChecks,
    ) {
    }

    /**
     * The checks with the given names, or all checks without names. Disabled checks are left out.
     *
     * @param list<string>|null $names
     *
     * @return list<BaseCheck>
     */
    public function checks(?array $names = null): array
    {
        return array_values(array_filter(
            [...$this->checks],
            fn (BaseCheck $check): bool => !\in_array($check->name(), $this->disabledChecks, true)
                && ($names === null || \in_array($check->name(), $names, true)),
        ));
    }

    /**
     * The latest result of the checks with the given names, or of all checks without names. Web checks are cheap, so
     * they run now. The others come from storage.
     *
     * @param list<string>|null $names
     *
     * @return list<RecordedResult>
     */
    public function latestResults(?array $names = null): array
    {
        $checkNames = array_map(static fn (BaseCheck $check): string => $check->name(), $this->checks($names));
        $results = array_intersect_key($this->resultStorage->all(), array_flip($checkNames));

        [$webChecks] = $this->groupByPermissionToRun([SystemCheckExecutionContext::WEB], $names);
        foreach ($this->runChecksByCategory($this->groupByCategory($webChecks)) as $result) {
            $results[$result->name] = new RecordedResult($result, $this->clock->now());
        }

        return array_values($results);
    }

    /**
     * Runs the checks with the given names in the background, or all checks without names.
     *
     * @param list<string>|null $names
     */
    public function queueCheck(?array $names = null): void
    {
        $known = array_map(static fn (BaseCheck $check): string => $check->name(), $this->checks());
        foreach ($names ?? [] as $name) {
            if (!\in_array($name, $known, true)) {
                throw SystemCheckException::unknownCheck($name);
            }
        }

        $this->messageBus->dispatch(new RunSystemChecks($names));
    }

    /**
     * Runs every check that is allowed in at least one of the given contexts, or only the checks with the given names.
     *
     * @param SystemCheckExecutionContext|list<SystemCheckExecutionContext> $contexts
     * @param list<string>|null $names
     *
     * @return array<Result>
     */
    public function check(SystemCheckExecutionContext|array $contexts, ?array $names = null): array
    {
        $contexts = \is_array($contexts) ? $contexts : [$contexts];
        [$allowedChecks, $disallowedChecks] = $this->groupByPermissionToRun($contexts, $names);

        $results = $this->runChecksByCategory($this->groupByCategory($allowedChecks));
        $skippedChecksResults = $this->skipChecks($disallowedChecks, \sprintf(
            'Check not allowed to run in this execution context: %s',
            implode(', ', array_map(static fn (SystemCheckExecutionContext $context) => $context->name, $contexts))
        ));

        $this->resultStorage->save($results);

        return array_merge($results, $skippedChecksResults);
    }

    /**
     * @param array<int, array<BaseCheck>> $categoryCheckCluster
     *
     * @return array<Result>
     */
    private function runChecksByCategory(array $categoryCheckCluster): array
    {
        $results = [];
        $shouldStop = false;

        foreach ($categoryCheckCluster as $category => $checks) {
            if ($shouldStop) {
                $results = array_merge($results, $this->skipChecks($checks, 'Check is not run due to previous failed checks.'));
                continue;
            }

            $checksResult = $this->runChecks($checks);
            $results = array_merge($results, $checksResult);
            if ($this->shouldStopRunning($checksResult, $category)) {
                $shouldStop = true;
            }
        }

        return $results;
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
     * @param list<SystemCheckExecutionContext> $contexts
     * @param list<string>|null $names
     *
     * @return array{array<BaseCheck>, array<BaseCheck>} segregated checks by permission to run
     */
    private function groupByPermissionToRun(array $contexts, ?array $names): array
    {
        $allowedChecks = [];
        $disallowedChecks = [];
        foreach ($this->checks($names) as $check) {
            if ($this->allowedToRunInAny($check, $contexts)) {
                $allowedChecks[] = $check;
            } else {
                $disallowedChecks[] = $check;
            }
        }

        return [$allowedChecks, $disallowedChecks];
    }

    /**
     * @param list<SystemCheckExecutionContext> $contexts
     */
    private function allowedToRunInAny(BaseCheck $check, array $contexts): bool
    {
        foreach ($contexts as $context) {
            if ($check->allowedToRunIn($context)) {
                return true;
            }
        }

        return false;
    }
}
