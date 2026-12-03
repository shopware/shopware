<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Privilege;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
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
 * @phpstan-type PrivilegeRule array{privilege: ?string, entityParam: ?string, operations: list<string>, whenArgument: ?string, whenArgumentEquals: ?string, exceptDryRun: bool, recordsArgument: ?string, operationsArgument: ?string, entityKey: ?string}
 */
#[Package('framework')]
class McpToolPrivilegeEnforcer
{
    private const DRY_RUN_ARGUMENT = 'dryRun';

    /**
     * @param array<string, list<PrivilegeRule>> $rules tool-name => the rules of its #[McpToolRequires] attributes
     * @param list<string> $toolNames the names of every class-based tool, which declares its privileges on the class and may declare none
     */
    public function __construct(
        private readonly array $rules,
        private readonly array $toolNames,
        private readonly AppMcpPrivilegeProvider $appPrivilegeProvider,
        private readonly DefinitionInstanceRegistry $registry,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments the arguments of the call as the client sent them
     *
     * @return list<string> the privileges the call needs and the context lacks, empty if the call may run
     */
    public function missingPrivileges(Context $context, string $toolName, array $arguments): array
    {
        $missing = [];

        foreach ($this->requiredPrivileges($toolName, $arguments) as $privilege) {
            if (!$context->isAllowed($privilege)) {
                $missing[] = $privilege;
            }
        }

        return $missing;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<string>
     */
    public function requiredPrivileges(string $toolName, array $arguments): array
    {
        // Every tool the container compiled declares its privileges on its class. Any other name is an app tool.
        if (!isset($this->rules[$toolName]) && !\in_array($toolName, $this->toolNames, true)) {
            return array_values(array_unique($this->appPrivilegeProvider->getAppToolPrivileges()[$toolName] ?? []));
        }

        $privileges = [];
        foreach ($this->rules[$toolName] ?? [] as $rule) {
            if (!$this->applies($rule, $arguments)) {
                continue;
            }

            foreach ($this->privilegesOf($rule, $arguments) as $privilege) {
                $privileges[] = $privilege;
            }
        }

        return array_values(array_unique($privileges));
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
            } elseif ($value === null || $value === '' || $value === []) {
                return false;
            }
        }

        // Only a literal `true`, or no value at all (the tools default to a dry run), skips the privilege.
        // The tool casts the value to bool, so anything else that is merely "falsy" must not pass as a dry run.
        if ($rule['exceptDryRun']) {
            $dryRun = \array_key_exists(self::DRY_RUN_ARGUMENT, $arguments) ? $arguments[self::DRY_RUN_ARGUMENT] : true;

            if ($dryRun === true) {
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
    private function privilegesOf(array $rule, array $arguments): array
    {
        if ($rule['privilege'] !== null) {
            return [$rule['privilege']];
        }

        if ($rule['operationsArgument'] !== null) {
            return $this->privilegesOfOperations($rule['entityParam'], $rule['operations'], $arguments[$rule['operationsArgument']] ?? null);
        }

        if ($rule['entityKey'] !== null && $rule['recordsArgument'] !== null) {
            return $this->privilegesOfEntitiesInRecords($rule['operations'], $rule['entityKey'], $arguments[$rule['recordsArgument']] ?? null);
        }

        $entityParam = $rule['entityParam'];
        $entity = $entityParam !== null ? ($arguments[$entityParam] ?? null) : null;

        // Without an entity the tool rejects the call as invalid, so there is nothing to name.
        if (!\is_scalar($entity) || (string) $entity === '') {
            return [];
        }

        $operations = $rule['operations'];

        if ($rule['recordsArgument'] !== null) {
            $operations = $this->operationsOfRecords($operations, (string) $entity, $arguments[$rule['recordsArgument']] ?? null);
        }

        return array_map(static fn (string $operation): string => $entity . ':' . $operation, $operations);
    }

    /**
     * Every record names its entity, so the call needs the operations for each distinct entity it names. A record
     * that names none, or records that cannot be read, name nothing here: the tool rejects such a call as invalid
     * before it reads or writes anything.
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

            if (\is_string($entity) && $entity !== '') {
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
     * `create` is needed for a record whose id does not exist yet, which includes a record without an `id` and one
     * with a client-generated id, `update` for a record whose id exists. A call without records still needs
     * `create`, like the tool treated it before. Records that cannot be read need every operation, the tool
     * answers them with an invalid-arguments error afterwards.
     *
     * @param list<string> $operations
     *
     * @return list<string>
     */
    private function operationsOfRecords(array $operations, string $entity, mixed $records): array
    {
        $decoded = \is_string($records) ? json_decode($records, true) : null;

        if (!\is_array($decoded)) {
            return $operations;
        }

        [$needsCreate, $needsUpdate] = $this->recordOperations($entity, \array_is_list($decoded) ? $decoded : [$decoded]);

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
     * @param list<mixed> $records
     *
     * @return array{bool, bool}
     */
    private function recordOperations(string $entity, array $records): array
    {
        $needsCreate = false;
        $needsUpdate = false;
        $ids = [];

        foreach ($records as $record) {
            if (\is_array($record) && isset($record['id']) && \is_string($record['id']) && Uuid::isValid($record['id'])) {
                $ids[] = $record['id'];
            } else {
                $needsCreate = true;
            }
        }

        if ($ids !== []) {
            $existing = $this->existingIds($entity, array_values(array_unique($ids)));

            foreach ($ids as $id) {
                if (isset($existing[$id])) {
                    $needsUpdate = true;
                } else {
                    $needsCreate = true;
                }
            }
        }

        return [$needsCreate, $needsUpdate];
    }

    /**
     * The privileges of a batch: `delete` for a delete operation, and for an upsert record `create` when its id does
     * not exist yet and `update` when it does, on the entity of each operation, like `recordsArgument`. An operation
     * without an entity, or a batch that is no valid JSON, names no privilege: the tool rejects it as invalid before
     * it writes anything.
     *
     * @param list<string> $operations the operations the instance allows
     *
     * @return list<string>
     */
    private function privilegesOfOperations(?string $entityKey, array $operations, mixed $batch): array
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
            if (!\is_string($entity) || $entity === '') {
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
            [$needsCreate, $needsUpdate] = $this->recordOperations($entity, $records[$group] ?? []);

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
     * @param list<string> $ids valid hex ids
     *
     * @return array<string, true> the given ids that exist, as keys
     */
    private function existingIds(string $entity, array $ids): array
    {
        if (!$this->registry->has($entity)) {
            return [];
        }

        $definition = $this->registry->getByEntityName($entity);

        if ($definition->getPrimaryKeys()->get('id') === null) {
            // An entity without an `id` primary key, such as a mapping, cannot be told apart by it, so the record counts as existing.
            return array_fill_keys($ids, true);
        }

        $query = 'SELECT LOWER(HEX(`id`)) FROM ' . EntityDefinitionQueryHelper::escape($definition->getEntityName()) . ' WHERE `id` IN (:ids)';
        $params = ['ids' => array_map(Uuid::fromHexToBytes(...), $ids)];
        $types = ['ids' => ArrayParameterType::BINARY];

        if ($definition->isVersionAware()) {
            $query .= ' AND `version_id` = :version';
            $params['version'] = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        }

        /** @var list<string> $found */
        $found = $this->connection->fetchFirstColumn($query, $params, $types);

        return array_fill_keys($found, true);
    }
}
