<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Log\Package;

/**
 * What one mapping is converted against: the old slots its expressions read from, and which of them it read or
 * placed, so a block mapping can append the slots it left out.
 *
 * @internal
 */
#[Package('discovery')]
final class CmsConversionScope
{
    /**
     * @var array<string, true> slot names an expression read from
     */
    private array $read = [];

    /**
     * @var array<string, true> slot names placed through a `slot` node
     */
    private array $placed = [];

    /**
     * @param array<string, CmsSlotSource> $sources keyed by slot name
     * @param string|null $ownSlot the slot an expression without `slot` reads from; null in a block mapping
     * @param string $sectionPosition `main` or `sidebar`, the position of the converted block in its section
     */
    public function __construct(
        public readonly array $sources,
        public readonly ?string $ownSlot,
        public readonly string $rootSource,
        public readonly CmsMigrationNotes $notes,
        public readonly string $sectionPosition = 'main',
    ) {
    }

    public function markRead(string $slotName): void
    {
        $this->read[$slotName] = true;
    }

    public function isRead(string $slotName): bool
    {
        return isset($this->read[$slotName]);
    }

    public function markPlaced(string $slotName): void
    {
        $this->placed[$slotName] = true;
    }

    public function isPlaced(string $slotName): bool
    {
        return isset($this->placed[$slotName]);
    }
}
