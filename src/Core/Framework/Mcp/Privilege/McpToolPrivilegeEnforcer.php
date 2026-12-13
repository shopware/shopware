<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Privilege;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Works out which privileges a tool call needs from what the tool declares and checks the caller for them.
 *
 * A core, plugin or bundle tool declares them with #[McpToolRequires], which McpToolAnalysisCompilerPass turns
 * into the rules this class receives. An app tool declares them as `<required-privileges>` in its `mcp.xml`,
 * read from the app storage. See McpToolPrivilegeReferenceHandler for where this runs, and
 * adr/2026-12-03-mcp-conditional-privileges.md for the conditional forms.
 *
 * @phpstan-type PrivilegeRule array{privilege: ?string, entityParam: ?string, operations: list<string>, whenArgument: ?string, whenArgumentEquals: ?string, exceptDryRun: bool, recordsArgument: ?string, operationsArgument: ?string, entityKey: ?string, modeArgument: ?string}
 */
#[Package('framework')]
class McpToolPrivilegeEnforcer
{
    /**
     * The argument an `exceptDryRun` rule reads.
     */
    public const DRY_RUN_ARGUMENT = 'dryRun';

    /**
     * The value of a `modeArgument` that leaves the operation to the other conditions of the rule.
     */
    private const MODE_UPSERT = 'upsert';

    /**
     * @param array<string, list<PrivilegeRule>> $rules tool-name => the rules of its #[McpToolRequires] attributes
     * @param list<string> $toolNames the names of every class-based tool, which declares its privileges on the class and may declare none
     * @param array<string, array<string, mixed>> $argumentDefaults tool-name => argument => the PHP default of the `__invoke()` parameter, for the arguments the rules read
     */
    public function __construct(
        private readonly array $rules,
        private readonly array $toolNames,
        private readonly AppMcpPrivilegeProvider $appPrivilegeProvider,
        private readonly DefinitionInstanceRegistry $registry,
        private readonly Connection $connection,
        private readonly array $argumentDefaults = [],
    ) {
    }

    /**
     * @param array<string, mixed> $arguments the arguments of the call as the client sent them, the enforcer applies the defaults of the tool itself
     *
     * @return list<string> the privileges the call needs and the context lacks, empty if the call may run
     */
    public function missingPrivileges(Context $context, string $toolName, array $arguments): array
    {
        $missing = [];

        foreach ($this->requiredPrivileges($toolName, $arguments, $context) as $privilege) {
            if (!$context->isAllowed($privilege)) {
                $missing[] = $privilege;
            }
        }

        return $missing;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param Context|null $context the caller, see recordOperations() for what it changes
     *
     * @return list<string>
     */
    public function requiredPrivileges(string $toolName, array $arguments, ?Context $context = null): array
    {
        // Every tool the container compiled declares its privileges on its class. Any other name is an app tool.
        if (!isset($this->rules[$toolName]) && !\in_array($toolName, $this->toolNames, true)) {
            return array_values(array_unique($this->appPrivilegeProvider->getAppToolPrivileges()[$toolName] ?? []));
        }

        $arguments = $this->withDefaults($toolName, $arguments);

        $privileges = [];
        foreach ($this->rules[$toolName] ?? [] as $rule) {
            if (!$this->applies($rule, $arguments)) {
                continue;
            }

            foreach ($this->privilegesOf($rule, $arguments, $context) as $privilege) {
                $privileges[] = $privilege;
            }
        }

        return array_values(array_unique($privileges));
    }

    /**
     * The MCP SDK calls `__invoke()` with the PHP default of a parameter the call leaves out or sets to null, so the
     * rules are evaluated on the same values. An argument without a default stays as the client sent it.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function withDefaults(string $toolName, array $arguments): array
    {
        foreach ($this->argumentDefaults[$toolName] ?? [] as $name => $default) {
            if (!isset($arguments[$name])) {
                $arguments[$name] = $default;
            }
        }

        return $arguments;
    }

    /**
     * @param PrivilegeRule $rule
     * @param array<string, mixed> $arguments
     */
    private function applies(array $rule, array $arguments): bool
    {
        if ($rule['whenArgument'] !== null) {
            $value = $arguments[$rule['whenArgument']] ?? null;

            if ($rule['whenArgumentEquals'] !== null) {
                // A string argument is cast from whatever scalar the client sent, so compare it the same way.
                // A value that is no scalar stays, as the tool cannot read it either.
                if ($value === null || (\is_scalar($value) && (string) $value !== $rule['whenArgumentEquals'])) {
                    return false;
                }
            } elseif ($value === null || $value === false || $value === '' || $value === []) {
                // `false` counts as not set, so a boolean flag needs the privilege only while it is true.
                // It is also what a tool that casts the argument to a string reads as an empty string.
                return false;
            }
        }

        // Only a literal `true`, sent or the default of the tool, skips the privilege. A tool whose `dryRun` has no
        // default, or no `dryRun` at all, never runs as a dry run by default, so a missing value needs the privilege.
        // The tool casts the value to bool, so anything else that is merely "falsy" must not pass as a dry run.
        if ($rule['exceptDryRun']) {
            if (($arguments[self::DRY_RUN_ARGUMENT] ?? null) === true) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param PrivilegeRule $rule
     * @param array<string, mixed> $arguments
     *
     * @return list<string>
     */
    private function privilegesOf(array $rule, array $arguments, ?Context $context): array
    {
        if ($rule['privilege'] !== null) {
            return [$rule['privilege']];
        }

        if ($rule['operationsArgument'] !== null) {
            return $this->privilegesOfOperations($rule['entityParam'], $rule['operations'], $arguments[$rule['operationsArgument']] ?? null, $context);
        }

        if ($rule['entityKey'] !== null && $rule['recordsArgument'] !== null) {
            return $this->privilegesOfEntitiesInRecords($rule['operations'], $rule['entityKey'], $arguments[$rule['recordsArgument']] ?? null);
        }

        $entityParam = $rule['entityParam'];
        $entity = $entityParam !== null ? ($arguments[$entityParam] ?? null) : null;

        // Without an entity the tool rejects the call as invalid, so there is nothing to name. An unknown entity
        // names nothing either: the tool rejects it before it reads or writes anything and suggests the entity the
        // caller meant, which a `<unknown>:read` privilege nobody holds would hide.
        if (!\is_scalar($entity) || (string) $entity === '' || !$this->registry->has((string) $entity)) {
            return [];
        }

        $operations = $rule['operations'];

        if ($rule['modeArgument'] !== null && \array_key_exists($rule['modeArgument'], $arguments) && $arguments[$rule['modeArgument']] !== self::MODE_UPSERT) {
            $operations = $this->operationsOfMode($operations, $arguments[$rule['modeArgument']]);
        } elseif ($rule['recordsArgument'] !== null) {
            $operations = $this->operationsOfRecords($operations, (string) $entity, $arguments[$rule['recordsArgument']] ?? null, $context);
        }

        return array_map(static fn (string $operation): string => $entity . ':' . $operation, $operations);
    }

    /**
     * Every record names its entity, so the call needs the operations for each distinct entity it names. A record
     * that names none or an unknown entity, or records that cannot be read, name nothing here: the tool rejects such
     * a call as invalid before it reads or writes anything.
     *
     * @param list<string> $operations
     *
     * @return list<string>
     */
    private function privilegesOfEntitiesInRecords(array $operations, string $entityKey, mixed $records): array
    {
        $decoded = \is_string($records) ? json_decode($records, true) : $records;

        if (!\is_array($decoded)) {
            return [];
        }

        $entities = [];
        foreach (\array_is_list($decoded) ? $decoded : [$decoded] as $record) {
            $entity = \is_array($record) ? ($record[$entityKey] ?? null) : null;

            if (\is_string($entity) && $entity !== '' && $this->registry->has($entity)) {
                $entities[$entity] = true;
            }
        }

        $privileges = [];
        foreach (array_keys($entities) as $entity) {
            foreach ($operations as $operation) {
                $privileges[] = $entity . ':' . $operation;
            }
        }

        return $privileges;
    }

    /**
     * A mode that is one of the operations of the rule needs only that operation, whatever the records hold: the tool
     * then performs only that operation and fails for a record that does not fit it. No ids are looked up. Any other
     * value needs every operation, the tool rejects it as invalid anyway.
     *
     * @param list<string> $operations
     *
     * @return list<string>
     */
    private function operationsOfMode(array $operations, mixed $mode): array
    {
        if (\is_string($mode) && \in_array($mode, $operations, true)) {
            return [$mode];
        }

        return $operations;
    }

    /**
     * `create` is needed for a record whose id does not exist yet, which includes a record without an `id` and one
     * with a client-generated id, `update` for a record whose id exists. A call without records still needs
     * `create`, like the tool treated it before. Records that cannot be read need every operation, the tool
     * answers them with an invalid-arguments error afterwards.
     *
     * @param list<string> $operations
     *
     * @return list<string>
     */
    private function operationsOfRecords(array $operations, string $entity, mixed $records, ?Context $context): array
    {
        $decoded = \is_string($records) ? json_decode($records, true) : null;

        if (!\is_array($decoded)) {
            return $operations;
        }

        [$needsCreate, $needsUpdate] = $this->recordOperations($entity, \array_is_list($decoded) ? $decoded : [$decoded], $context);

        if (!$needsCreate && !$needsUpdate) {
            $needsCreate = true;
        }

        return array_values(array_filter(
            $operations,
            static fn (string $operation): bool => match ($operation) {
                'create' => $needsCreate,
                'update' => $needsUpdate,
                default => true,
            },
        ));
    }

    /**
     * Whether the records need `create`, because a record has no valid id or its id does not exist yet, and
     * whether they need `update`, because the id of a record exists.
     *
     * Only a caller that holds exactly one of `<entity>:create` and `<entity>:update` gets its ids looked up, as
     * only then the answer decides the call. A caller that holds both needs no lookup, and a caller that holds
     * neither needs both for any record with an id: looking its ids up would tell it which ids exist in a table
     * it may not even read.
     *
     * An id is looked up in the version the DAL writes its record to: the `versionId` of the record if it is a valid
     * id, else the version of the context. Without a context, as in tests that only ask for the declared
     * privileges, that is the live version.
     *
     * An entity without an `id` primary key, such as a translation or a mapping, is identified by the combination of
     * its primary key fields instead. A record that sets none of them to a valid id needs `create`, as the DAL cannot
     * match it to a row. The version part of that key follows the same rule as above.
     *
     * @param list<mixed> $records
     *
     * @return array{bool, bool}
     */
    private function recordOperations(string $entity, array $records, ?Context $context): array
    {
        $needsCreate = false;
        $needsUpdate = false;
        $contextVersionId = $context?->getVersionId() ?? Defaults::LIVE_VERSION;
        $idsByVersion = [];
        $compositeKeys = [];
        $definition = $this->registry->getByEntityName($entity);
        $composite = $definition->getPrimaryKeys()->get('id') === null;

        foreach ($records as $record) {
            if ($composite) {
                $key = \is_array($record) ? $this->compositeKey($definition, $record, $contextVersionId) : null;

                if ($key === null) {
                    $needsCreate = true;
                } else {
                    $compositeKeys[] = $key;
                }

                continue;
            }

            if (\is_array($record) && isset($record['id']) && \is_string($record['id']) && Uuid::isValid($record['id'])) {
                $versionId = isset($record['versionId']) && \is_string($record['versionId']) && Uuid::isValid($record['versionId']) ? $record['versionId'] : $contextVersionId;
                $idsByVersion[$versionId][] = $record['id'];
            } else {
                $needsCreate = true;
            }
        }

        if ($idsByVersion === [] && $compositeKeys === []) {
            return [$needsCreate, $needsUpdate];
        }

        if ($context !== null && $context->isAllowed($entity . ':create') === $context->isAllowed($entity . ':update')) {
            return [true, true];
        }

        foreach ($idsByVersion as $versionId => $ids) {
            $existing = $this->existingIds($entity, array_values(array_unique($ids)), $versionId);

            foreach ($ids as $id) {
                if (isset($existing[$id])) {
                    $needsUpdate = true;
                } else {
                    $needsCreate = true;
                }
            }
        }

        foreach ($compositeKeys as $key) {
            if ($this->compositeKeyExists($definition, $key)) {
                $needsUpdate = true;
            } else {
                $needsCreate = true;
            }
        }

        return [$needsCreate, $needsUpdate];
    }

    /**
     * The privileges of a batch: `delete` for a delete operation, and for an upsert record `create` when its id does
     * not exist yet and `update` when it does, on the entity of each operation, like `recordsArgument`. An operation
     * without an entity or with an unknown one, or a batch that is no valid JSON, names no privilege: the tool rejects
     * it as invalid before it writes anything.
     *
     * @param list<string> $operations the operations the instance allows
     *
     * @return list<string>
     */
    private function privilegesOfOperations(?string $entityKey, array $operations, mixed $batch, ?Context $context): array
    {
        $decoded = \is_string($batch) ? json_decode($batch, true) : null;
        if (!\is_array($decoded)) {
            return [];
        }

        // Grouped by action and entity, in the order of the batch. The prefix keeps a numeric entity name a string key.
        $groups = [];
        $records = [];
        foreach ($decoded as $operation) {
            $entity = \is_array($operation) ? ($operation[$entityKey ?? 'entity'] ?? null) : null;
            if (!\is_string($entity) || $entity === '' || !$this->registry->has($entity)) {
                continue;
            }

            $delete = ($operation['action'] ?? null) === 'delete';
            $group = ($delete ? 'delete:' : 'upsert:') . $entity;
            $groups[$group] ??= [$entity, $delete];

            if (!$delete) {
                foreach (\is_array($operation['payload'] ?? null) ? $operation['payload'] : [] as $record) {
                    $records[$group][] = $record;
                }
            }
        }

        $needed = [];
        foreach ($groups as $group => [$entity, $delete]) {
            if ($delete) {
                $needed[] = [$entity, 'delete'];

                continue;
            }

            // One existence lookup per entity, not per operation, so a batch stays one query per table.
            [$needsCreate, $needsUpdate] = $this->recordOperations($entity, $records[$group] ?? [], $context);

            if ($needsCreate) {
                $needed[] = [$entity, 'create'];
            }

            if ($needsUpdate) {
                $needed[] = [$entity, 'update'];
            }
        }

        $privileges = [];
        foreach ($needed as [$entity, $needs]) {
            if (\in_array($needs, $operations, true)) {
                $privileges[] = $entity . ':' . $needs;
            }
        }

        return $privileges;
    }

    /**
     * @param array<mixed> $record
     *
     * @return array<string, string>|null the binary value of every primary key column by its storage name, null if a
     *                                    part of the key is no valid id
     */
    private function compositeKey(EntityDefinition $definition, array $record, string $contextVersionId): ?array
    {
        $key = [];

        foreach ($definition->getPrimaryKeys() as $field) {
            if (!$field instanceof FkField && !$field instanceof IdField) {
                // The key cannot be told apart by an id, so the record cannot be matched.
                return null;
            }

            $value = $record[$field->getPropertyName()] ?? null;

            if ($field instanceof VersionField || $field instanceof ReferenceVersionField) {
                $value = \is_string($value) && Uuid::isValid($value) ? $value : $contextVersionId;
            }

            if (!\is_string($value) || !Uuid::isValid($value)) {
                return null;
            }

            $key[$field->getStorageName()] = Uuid::fromHexToBytes($value);
        }

        return $key === [] ? null : $key;
    }

    /**
     * @param array<string, string> $key
     */
    private function compositeKeyExists(EntityDefinition $definition, array $key): bool
    {
        $conditions = [];
        $params = [];

        $index = 0;

        foreach ($key as $column => $value) {
            $name = 'k' . $index++;
            $conditions[] = EntityDefinitionQueryHelper::escape($column) . ' = :' . $name;
            $params[$name] = $value;
        }

        $query = 'SELECT 1 FROM ' . EntityDefinitionQueryHelper::escape($definition->getEntityName()) . ' WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1';

        return $this->connection->fetchOne($query, $params) !== false;
    }

    /**
     * @param string $entity a registered entity, see privilegesOf()
     * @param list<string> $ids valid hex ids
     *
     * @return array<string, true> the given ids that exist in the version, as keys
     */
    private function existingIds(string $entity, array $ids, string $versionId): array
    {
        $definition = $this->registry->getByEntityName($entity);

        $query = 'SELECT LOWER(HEX(`id`)) FROM ' . EntityDefinitionQueryHelper::escape($definition->getEntityName()) . ' WHERE `id` IN (:ids)';
        $params = ['ids' => array_map(Uuid::fromHexToBytes(...), $ids)];
        $types = ['ids' => ArrayParameterType::BINARY];

        if ($definition->isVersionAware()) {
            $query .= ' AND `version_id` = :version';
            $params['version'] = Uuid::fromHexToBytes($versionId);
        }

        /** @var list<string> $found */
        $found = $this->connection->fetchFirstColumn($query, $params, $types);

        return array_fill_keys($found, true);
    }
}
