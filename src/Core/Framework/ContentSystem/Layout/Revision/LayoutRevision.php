<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Revision;

use Shopware\Core\Framework\Log\Package;

/**
 * An immutable saved state of a layout. Its tree lives in its own row and is read only where a caller needs
 * it, see {@see LayoutRevisionStore::tree()}. `publishedAt` and `publishedBy` describe the first draft publication
 * that put it live, `null` for a state only ever live through a write that bypassed publishing. `lastLiveAt` and
 * `liveSequence` describe the latest time it went live, the sequence ordering the live moves of one layout.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionServiceTest
 */
#[Package('framework')]
final readonly class LayoutRevision
{
    public function __construct(
        public string $id,
        public ?string $parent,
        public \DateTimeImmutable $createdAt,
        public ?string $createdBy,
        public ?\DateTimeImmutable $publishedAt = null,
        public ?string $publishedBy = null,
        public ?\DateTimeImmutable $lastLiveAt = null,
        public ?int $liveSequence = null,
    ) {
    }
}
