<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * What a persisted request writes to: the live layout or, with `draftId`, a draft. `expectedHeadRevisionId` names the
 * revision the caller last saw, the live revision or the draft head, and is required either way.
 *
 * @internal
 */
#[Package('framework')]
final readonly class MutationTarget
{
    private function __construct(
        public ?string $draftId,
        public string $expectedHeadRevisionId,
    ) {
    }

    public static function fromRequest(?string $draftId, ?string $expectedHeadRevisionId): self
    {
        if ($expectedHeadRevisionId === null) {
            throw ContentSystemException::missingRequestParameter('expectedHeadRevisionId');
        }

        return new self(
            $draftId !== null ? self::revisionId('draftId', $draftId) : null,
            self::revisionId('expectedHeadRevisionId', $expectedHeadRevisionId),
        );
    }

    /**
     * For a request that only targets a draft, such as publishing or discarding it.
     */
    public static function draftFromRequest(?string $draftId, ?string $expectedHeadRevisionId): self
    {
        if ($draftId === null) {
            throw ContentSystemException::missingRequestParameter('draftId');
        }

        return self::fromRequest($draftId, $expectedHeadRevisionId);
    }

    /**
     * @phpstan-assert-if-true !null $this->draftId
     */
    public function isDraft(): bool
    {
        return $this->draftId !== null;
    }

    public static function revisionId(string $field, string $value): string
    {
        if (!Uuid::isValid($value)) {
            throw ContentSystemException::invalidRevisionId($field, $value);
        }

        return $value;
    }
}
