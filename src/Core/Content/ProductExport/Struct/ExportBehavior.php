<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\Struct;

use Shopware\Core\Framework\Log\Package;

#[Package('inventory')]
class ExportBehavior
{
    public function __construct(
        private readonly bool $ignoreCache = false,
        private readonly bool $includeInactive = false,
        private readonly bool $batchMode = false,
        private readonly bool $generateHeader = true,
        private readonly bool $generateFooter = true,
        private readonly int $offset = 0,
        private readonly bool $allowEmpty = false,
        private readonly bool $sparse = false,
    ) {
    }

    public function ignoreCache(): bool
    {
        return $this->ignoreCache;
    }

    public function includeInactive(): bool
    {
        return $this->includeInactive;
    }

    public function batchMode(): bool
    {
        return $this->batchMode;
    }

    public function generateHeader(): bool
    {
        return $this->generateHeader;
    }

    public function generateFooter(): bool
    {
        return $this->generateFooter;
    }

    /**
     * Resume position for the next partial-generation batch (0 starts a fresh run).
     */
    public function offset(): int
    {
        return $this->offset;
    }

    public function allowEmpty(): bool
    {
        return $this->allowEmpty;
    }

    public function sparse(): bool
    {
        return $this->sparse;
    }
}
