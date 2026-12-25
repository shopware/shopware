<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\ScheduledTask;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

#[Package('inventory')]
class ProductExportPartialGeneration implements AsyncMessageInterface
{
    /**
     * Has a default value, so messages that were queued before runs had an ID can still be read.
     */
    private ?string $runId = null;

    /**
     * @internal
     */
    public function __construct(
        private readonly string $productExportId,
        private readonly string $salesChannelId,
        private readonly int $offset = 0,
        ?string $runId = null
    ) {
        $this->runId = $runId;
    }

    /**
     * Resume position for the next partial-generation batch (0 starts a fresh run).
     */
    public function getOffset(): int
    {
        return $this->offset;
    }

    public function getProductExportId(): string
    {
        return $this->productExportId;
    }

    public function getSalesChannelId(): string
    {
        return $this->salesChannelId;
    }

    /**
     * Null for a fresh run, and for messages that were queued before runs had an ID.
     */
    public function getRunId(): ?string
    {
        return $this->runId;
    }
}
