<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\TestCaseBase\_fixtures\BootstrapperIndexerPlugin;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexer;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;

/**
 * @internal
 */
class OwnTableIndexer extends EntityIndexer
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function getName(): string
    {
        return 'bootstrapper_indexer_plugin.own_table';
    }

    public function iterate(?array $offset): ?EntityIndexingMessage
    {
        $this->connection->fetchOne('SELECT COUNT(*) FROM `bootstrapper_indexer_plugin_entry`');

        return null;
    }

    public function update(EntityWrittenContainerEvent $event): ?EntityIndexingMessage
    {
        return null;
    }

    public function handle(EntityIndexingMessage $message): void
    {
    }

    public function getTotal(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `bootstrapper_indexer_plugin_entry`');
    }

    public function getDecorated(): EntityIndexer
    {
        throw new \LogicException('The fixture indexer has no decorated indexer.');
    }
}
