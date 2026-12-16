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
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Looks at the commands of one MCP upsert before the DAL executes them, as a listener of the {@see EntityWriteEvent}.
 * The DAL has built every command by then, nested ones included, and has not written anything yet.
 *
 * It does two things the written events cannot tell afterwards:
 * - It checks the write type of every record of the written entity, like the DAL does for a create or an update,
 *   see WriteCommandQueue::ensureIs(), and names each record that does not match by its path and id.
 *   The DAL only names the entity, so the upsert tool writes with an upsert and lets this check abort it instead,
 *   with an {@see McpException} before the DAL executes a command.
 *   Unlike the DAL, it counts a stored link of a mapping entity as an update, so mode `update` accepts an existing link.
 * - It finds the links of a mapping entity, such as `product_category`, that are already stored.
 *   The DAL always builds an insert for a link and writes it with ON DUPLICATE KEY UPDATE, so it reports a stored link as an insert.
 */
#[Package('framework')]
final class McpWriteInspection
{
    /**
     * @var list<array{path: string, entity: string, id?: string, primaryKey?: array<string, string>, problem: string}>
     */
    private array $mismatches = [];

    /**
     * @var array<string, array<string, true>> the identities of the stored links, joined with `|`, by entity name
     */
    private array $storedLinks = [];

    private bool $inspected = false;

    /**
     * @param class-string<InsertCommand|UpdateCommand>|null $expectedCommand the command every record of the written
     *                                                                        entity must get, null to accept either
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpRecordExistence $recordExistence,
        private readonly EntityDefinition $definition,
        private readonly Context $context,
        private readonly ?string $expectedCommand,
    ) {
    }

    public function __invoke(EntityWriteEvent $event): void
    {
        // Only the first write of the call is the upsert itself; a write that follows it, e.g. a version commit, is not.
        if ($this->inspected || $event->getContext() !== $this->context) {
            return;
        }

        $this->inspected = true;

        $this->findStoredLinks($event->getCommands());
        $this->checkWriteTypes($event->getCommands());
    }

    /**
     * @return list<array{path: string, entity: string, id?: string, primaryKey?: array<string, string>, problem: string}>
     */
    public function mismatches(): array
    {
        return $this->mismatches;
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
    private function checkWriteTypes(array $commands): void
    {
        if ($this->expectedCommand === null) {
            return;
        }

        $entity = $this->definition->getEntityName();
        $hasId = $this->definition->getPrimaryKeys()->get('id') !== null;
        // Only a key made of ids can be read back from the command, see McpRecordExistence::identifies().
        $identifies = $this->recordExistence->identifies($this->definition);
        $problem = $this->expectedCommand === InsertCommand::class
            ? 'already exists, mode "create" would overwrite it'
            : 'does not exist, mode "update" would create it';

        foreach ($commands as $command) {
            if ($command->getEntityName() !== $entity || (!$command instanceof InsertCommand && !$command instanceof UpdateCommand)) {
                continue;
            }

            $key = $identifies ? $this->keyOf($this->definition, $command) : null;

            // The DAL builds an insert for every link of a mapping entity, so whether it exists decides for a link.
            $isInsert = $command instanceof InsertCommand
                && !($key !== null && isset($this->storedLinks[$entity][implode('|', $key->identity)]));

            if ($isInsert === ($this->expectedCommand === InsertCommand::class)) {
                continue;
            }

            $identifier = [];
            if ($key !== null) {
                $identifier = $hasId ? ['id' => $key->identity['id']] : ['primaryKey' => $this->primaryKey($key)];
            }

            $this->mismatches[] = ['path' => $command->getPath(), 'entity' => $entity, ...$identifier, 'problem' => $problem];
        }

        if ($this->mismatches !== []) {
            // Stops the write before the DAL executes a command, as WriteCommandQueue::ensureIs() would.
            throw McpException::writeCommandMismatch($this->definition->getEntityName(), $this->expectedCommand === InsertCommand::class ? 'create' : 'update');
        }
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
     * The full primary key of a record, versions included, in the order of the definition.
     *
     * @return array<string, string>
     */
    private function primaryKey(McpRecordKey $key): array
    {
        $parts = [...$key->identity, ...$key->version];
        $primaryKey = [];

        foreach ($this->definition->getPrimaryKeys() as $field) {
            $name = $field->getPropertyName();
            if (isset($parts[$name])) {
                $primaryKey[$name] = $parts[$name];
            }
        }

        return $primaryKey;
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
