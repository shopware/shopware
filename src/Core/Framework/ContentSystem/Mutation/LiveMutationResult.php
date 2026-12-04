<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final readonly class LiveMutationResult
{
    public function __construct(
        public MutationResult $mutation,
        public string $liveRevisionId,
    ) {
    }
}
