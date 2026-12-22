<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Sync;

use Doctrine\DBAL\ConnectionException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
interface SyncServiceInterface
{
    /**
     * An implementation must hand the written event of the batch to `$behavior->getWrittenCallback()`, if one is set,
     * before it dispatches that event, and for a dry run as well. Callers rely on it to learn what was written:
     * the MCP tool `shopware-entity-sync` reports empty `results` for a batch whose event it never receives.
     *
     * @param list<SyncOperation> $operations
     *
     * @throws ConnectionException
     */
    public function sync(array $operations, Context $context, SyncBehavior $behavior): SyncResult;
}
