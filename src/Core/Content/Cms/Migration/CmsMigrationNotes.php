<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Log\Package;

/**
 * Collects everything one page migration dropped, replaced or could not carry over.
 *
 * @internal
 */
#[Package('discovery')]
final class CmsMigrationNotes
{
    /**
     * @var list<string>
     */
    private array $notes = [];

    public function add(string $note): void
    {
        $this->notes[] = $note;
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return $this->notes;
    }
}
