<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig\Extension;

use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;

/**
 * Holds a stack of per-render memoization frames attached to a Twig environment.
 *
 * Each render()/display() call pushes a fresh frame and pops it in `finally`,
 * isolating nested renders and preventing stale entries from leaking across renders.
 *
 * @internal
 */
#[Package('framework')]
class RenderCacheExtension extends AbstractExtension implements ResetInterface
{
    /**
     * @var list<array<string, mixed>>
     */
    private array $frames = [];

    /**
     * Memoizes a value on the given Twig environment's RenderCacheExtension if registered
     * and a render scope is active; otherwise computes the value without caching.
     *
     * Callers should prefix keys with their class name to avoid collisions across extensions.
     *
     * @template T
     *
     * @param \Closure(): T $compute
     *
     * @return T
     */
    public static function memoizeOn(Environment $twig, string $key, \Closure $compute): mixed
    {
        if (!$twig->hasExtension(self::class)) {
            return $compute();
        }

        return $twig->getExtension(self::class)->memoize($key, $compute);
    }

    /**
     * Runs a callback inside an isolated render cache frame.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function scope(\Closure $callback): mixed
    {
        $this->frames[] = [];

        try {
            return $callback();
        } finally {
            array_pop($this->frames);
        }
    }

    /**
     * Memoizes a value for the duration of the active render scope.
     * Outside an active scope, computes the value without caching.
     *
     * Callers should prefix keys with their class name to avoid collisions across extensions.
     *
     * @template T
     *
     * @param \Closure(): T $compute
     *
     * @return T
     */
    public function memoize(string $key, \Closure $compute): mixed
    {
        $depth = \count($this->frames);
        if ($depth === 0) {
            return $compute();
        }

        $frame = $depth - 1;
        if (\array_key_exists($key, $this->frames[$frame])) {
            /** @var T */
            return $this->frames[$frame][$key];
        }

        $value = $compute();
        $this->frames[$frame][$key] = $value;

        return $value;
    }

    public function reset(): void
    {
        $this->frames = [];
    }
}
