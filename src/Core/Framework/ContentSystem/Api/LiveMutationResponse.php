<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Mutation\LiveMutationResult;
use Shopware\Core\Framework\Log\Package;

/**
 * The mutation response of a live mutation, plus the revision it made live: the `expectedHeadRevisionId` of the next
 * live edit.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Api\ContentLayoutMutationControllerTest
 */
#[Package('framework')]
final readonly class LiveMutationResponse implements \JsonSerializable
{
    private function __construct(
        private LiveMutationResult $result,
        private MutationResponse $mutation,
    ) {
    }

    public static function fromResult(LiveMutationResult $result, StoredElementCodec $elementCodec): self
    {
        return new self($result, MutationResponse::fromResult($result->mutation, $elementCodec));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            ...$this->mutation->jsonSerialize(),
            'liveRevisionId' => $this->result->liveRevisionId,
        ];
    }
}
