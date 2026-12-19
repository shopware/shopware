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
            $duration = array_sum(array_map(
                static fn (StopwatchPeriod $period): float|int => $period->getDuration(),
                $stopwatchEvent->getPeriods()
            ));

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

    private static function toToken(string $title): string
    {
        return (string) preg_replace('/[^!#$%&\'*+.^_`|~0-9A-Za-z-]+/', '-', str_replace('::', '.', $title));
    }
}
