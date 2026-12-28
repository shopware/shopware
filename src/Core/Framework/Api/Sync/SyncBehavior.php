<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Sync;

use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
class SyncBehavior
{
    /**
     * @param list<string> $skipIndexers
     * @param list<string> $onlyIndexers
     * @param (\Closure(EntityWrittenContainerEvent): void)|null $writtenCallback receives the event of what was written, with the operation of every record, before it is dispatched; a dry-run is handed over here and never dispatched
     */
    public function __construct(
        protected ?string $indexingBehavior = null,
        protected array $skipIndexers = [],
        protected array $onlyIndexers = [],
        protected ?\Closure $writtenCallback = null,
    ) {
    }

    public function getIndexingBehavior(): ?string
    {
        return $this->indexingBehavior;
    }

    /**
     * @return list<string>
     */
    public function getSkipIndexers(): array
    {
        return $this->skipIndexers;
    }

    /**
     * @return list<string>
     */
    public function getOnlyIndexers(): array
    {
        return $this->onlyIndexers;
    }

    /**
     * @return (\Closure(EntityWrittenContainerEvent): void)|null
     */
    public function getWrittenCallback(): ?\Closure
    {
        return $this->writtenCallback;
    }
}
