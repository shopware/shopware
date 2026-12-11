<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Util;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * Marks the code that runs as a dry-run: a write whose transaction is rolled back at the end.
 *
 * It sets {@see Context::DRY_RUN} for everything that has the context at hand. The message bus has no context,
 * so {@see self::isActive()} tells the `DryRunMiddleware` that it must not send anything while the scope is open.
 * The scope is process-wide and closed again in a `finally`, so a failing operation can't leave it open in a
 * long-running worker.
 *
 * @internal
 */
#[Package('framework')]
final class DryRunScope
{
    private static int $depth = 0;

    public static function isActive(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Flows are skipped as well, because a flow reacts to a change that does not exist.
     *
     * @template TResult
     *
     * @param \Closure(): TResult $operation
     *
     * @return TResult
     */
    public static function run(Context $context, \Closure $operation): mixed
    {
        // a state that was set before stays set when the scope ends
        $added = array_values(array_filter(
            [Context::DRY_RUN, Context::SKIP_TRIGGER_FLOW],
            static fn (string $state): bool => !$context->hasState($state)
        ));

        $context->addState(...$added);
        ++self::$depth;

        try {
            return $operation();
        } finally {
            --self::$depth;

            foreach ($added as $state) {
                $context->removeState($state);
            }
        }
    }
}
