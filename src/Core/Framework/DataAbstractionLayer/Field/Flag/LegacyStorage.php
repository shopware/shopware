<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Field\Flag;

use Shopware\Core\Framework\Log\Package;

/**
 * Prefers a legacy text column until an indexer clears it while writing the replacement binary column.
 *
 * @internal
 */
#[Package('framework')]
class LegacyStorage extends Flag
{
    public function __construct(private readonly string $storageName)
    {
    }

    public function getStorageName(): string
    {
        return $this->storageName;
    }

    public function parse(): \Generator
    {
        yield 'legacy_storage' => $this->storageName;
    }
}
