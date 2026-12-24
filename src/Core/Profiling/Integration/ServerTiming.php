<?php declare(strict_types=1);

namespace Shopware\Core\Profiling\Integration;

use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheHitEvent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Stopwatch\Stopwatch as SymfonyStopwatch;
use Symfony\Component\Stopwatch\StopwatchPeriod;

/**
 * @internal
 */
#[Package('framework')]
class ServerTiming implements ProfilerInterface
{
    private const HEADER = 'Server-Timing';

    private readonly SymfonyStopwatch $watch;

    private readonly bool $active;

    /**
     * @param array<string> $activeIntegrations
     */
    public function __construct(array $activeIntegrations = [])
    {
        $this->watch = new SymfonyStopwatch();
        $this->active = \in_array('ServerTiming', $activeIntegrations, true);
    }

    /**
     * @param array<string> $tags
     */
    public function start(string $title, string $category, array $tags): void
    {
        $this->watch->start($title, $category);
    }

    public function stop(string $title): void
    {
        $this->watch->stop($title);
    }

    public function onResponseEvent(ResponseEvent $event): void
    {
        $durations = [];
        foreach ($this->watch->getSectionEvents('__root__') as $title => $stopwatchEvent) {
            $duration = self::coveredTime($stopwatchEvent->getPeriods());

            if ($duration <= 0) {
                continue;
            }

            $name = self::toToken($title);
            $durations[$name] = ($durations[$name] ?? 0) + $duration;
        }

        if ($durations !== []) {
            $elements = [];
            foreach ($durations as $name => $duration) {
                $elements[] = \sprintf('%s;dur=%F', $name, $duration);
            }

            $event->getResponse()->headers->set(self::HEADER, implode(', ', $elements));
        }

        $this->watch->reset();
    }

    public function onHttpCacheHit(HttpCacheHitEvent $event): void
    {
        if ($this->active) {
            $event->response->headers->set(self::HEADER, 'cache;desc=hit');
        }
    }

    /**
     * @param array<StopwatchPeriod> $periods
     */
    private static function coveredTime(array $periods): float|int
    {
        usort($periods, static fn (StopwatchPeriod $a, StopwatchPeriod $b): int => $a->getStartTime() <=> $b->getStartTime());

        $total = 0;
        $coveredUntil = null;
        foreach ($periods as $period) {
            $start = $coveredUntil === null ? $period->getStartTime() : max($period->getStartTime(), $coveredUntil);
            if ($period->getEndTime() <= $start) {
                continue;
            }

            $total += $period->getEndTime() - $start;
            $coveredUntil = $period->getEndTime();
        }

        return $total;
    }

    private static function toToken(string $title): string
    {
        return (string) preg_replace('/[^!#$%&\'*+.^_`|~0-9A-Za-z-]+/', '-', str_replace('::', '.', $title));
    }
}
