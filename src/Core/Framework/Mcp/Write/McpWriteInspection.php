<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Write;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Looks at the commands of one MCP upsert before the DAL executes them, as a listener of the {@see EntityWriteEvent}.
 * The DAL has built every command by then, nested ones included, and has not written anything yet.
 *
 * It finds the links of a mapping entity, such as `product_category`, that are already stored, which the written
 * events cannot tell afterwards: the DAL always builds an insert for a link and writes it with ON DUPLICATE KEY UPDATE,
 * so it reports a stored link as an insert.
 */
#[Package('framework')]
final class McpWriteInspection
{
    /**
     * @var array<string, array<string, true>> the identities of the stored links, joined with `|`, by entity name
     */
    private array $storedLinks = [];

    private bool $inspected = false;

    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpRecordExistence $recordExistence,
        private readonly Context $context,
    ) {
    }

    public function __invoke(EntityWriteEvent $event): void
    {
        // Only the first write of the call is the write of the tool; a write that follows it, e.g. a version commit, is not.
        if ($this->inspected || $event->getContext() !== $this->context) {
            return;
        }

        $this->inspected = true;

        $this->findStoredLinks($event->getCommands());
    }

    /**
     * @param string|array<string, string> $primaryKey the primary key of a write result, without its version fields
     */
    public function isStoredLink(string $entity, string|array $primaryKey): bool
    {
        $identity = \is_array($primaryKey) ? implode('|', $primaryKey) : $primaryKey;

        return isset($this->storedLinks[$entity][$identity]);
    }

    /**
     * @param array<WriteCommand> $commands
     */
    private function findStoredLinks(array $commands): void
    {
        $keys = [];
        foreach ($commands as $index => $command) {
            if (!$command instanceof InsertCommand) {
                continue;
            }

            $definition = $this->registry->getByEntityName($command->getEntityName());
            if (!$definition instanceof MappingEntityDefinition || !$this->recordExistence->identifies($definition)) {
                continue;
            }

            $keys[$definition->getEntityName()][$index] = $this->keyOf($definition, $command);
        }

        foreach ($keys as $entity => $entityKeys) {
            $definition = $this->registry->getByEntityName($entity);

            foreach ($this->recordExistence->exist($definition, $entityKeys, $this->context) as $index => $stored) {
                if ($stored) {
                    $this->storedLinks[$entity][implode('|', $entityKeys[$index]->identity)] = true;
                }
            }
        }
    }

    /**
     * The key of a command as the DAL writes it, see {@see McpRecordExistence}.
     */
    private function keyOf(EntityDefinition $definition, WriteCommand $command): McpRecordKey
    {
        $primaryKey = $command->getPrimaryKey();
        $identity = [];
        $version = [];

        foreach ($definition->getPrimaryKeys() as $field) {
            if (!$field instanceof StorageAware || !isset($primaryKey[$field->getStorageName()])) {
                continue;
            }

            $value = Uuid::fromBytesToHex($primaryKey[$field->getStorageName()]);

            if ($field instanceof VersionField || $field instanceof ReferenceVersionField) {
                $version[$field->getPropertyName()] = $value;
            } else {
                $identity[$field->getPropertyName()] = $value;
            }
        }

        \assert($identity !== []);

        return new McpRecordKey($identity, $version);
    }
}
