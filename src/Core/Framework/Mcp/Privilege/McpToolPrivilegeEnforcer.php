<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Privilege;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Api\Sync\SyncFkResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Mcp\Write\McpRecordKey;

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
        private readonly McpRecordExistence $recordExistence,
        private readonly array $argumentDefaults = [],
        private readonly ?SyncFkResolver $fkResolver = null,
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

        return $this->dalPrivileges((string) $entity, $operations);
    }

    /**
     * The privileges the DAL checks for the operations on the entity, see AclWriteValidator: a write to a
     * translation is checked against its parent entity, an insert or update of it needs `update` of the parent,
     * which exists already, and a delete needs `delete` of the parent. Reading a translation needs its own `read`.
     * A mapping row is always written as an insert, a `REPLACE INTO` whether it exists or not, so writing one needs
     * `create` of the mapping entity and never `update`.
     *
     * @param list<string> $operations
     *
     * @return list<string>
     */
    private function dalPrivileges(string $entity, array $operations): array
    {
        $definition = $this->registry->getByEntityName($entity);
        if ($definition instanceof MappingEntityDefinition) {
            return array_values(array_unique(array_map(static fn (string $operation): string => $entity . ':' . ($operation === AclRoleDefinition::PRIVILEGE_UPDATE ? AclRoleDefinition::PRIVILEGE_CREATE : $operation), $operations)));
        }

        if (!$definition instanceof EntityTranslationDefinition) {
            return array_map(static fn (string $operation): string => $entity . ':' . $operation, $operations);
        }

        $parent = $definition->getParentDefinition()->getEntityName();

        return array_values(array_unique(array_map(static fn (string $operation): string => match ($operation) {
            AclRoleDefinition::PRIVILEGE_CREATE, AclRoleDefinition::PRIVILEGE_UPDATE => $parent . ':' . AclRoleDefinition::PRIVILEGE_UPDATE,
            AclRoleDefinition::PRIVILEGE_DELETE => $parent . ':' . AclRoleDefinition::PRIVILEGE_DELETE,
            default => $entity . ':' . $operation,
        }, $operations)));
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
        // Whether a mapping row exists changes nothing, the DAL inserts it either way, see dalPrivileges().
        if ($this->registry->getByEntityName($entity) instanceof MappingEntityDefinition) {
            return $operations;
        }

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
     * Whether the records need `create`, because a record has no valid key or its key is not stored yet, and
     * whether they need `update`, because the key of a record is stored or an earlier record of the call carries
     * it already: the DAL writes such a repeat as an update of the record it queued before.
     *
     * Only a caller that holds exactly one of `<entity>:create` and `<entity>:update` gets its keys looked up, as
     * only then the answer decides the call. A caller that holds both needs no lookup, and a caller that holds
     * neither needs both for any record with a key: looking its keys up would tell it which keys exist in a table
     * it may not even read.
     *
     * A record is identified by its full primary key, as the DAL writes it, see {@see McpRecordExistence}: the `id`
     * and the version it is written to, or the key fields of an entity without an `id`, such as a translation or a
     * mapping. Without a context, as in tests that only ask for the declared privileges, the version is the live one.
     *
     * @param list<mixed> $records
     *
     * @return array{bool, bool}
     */
    private function recordOperations(string $entity, array $records, ?Context $context): array
    {
        $definition = $this->registry->getByEntityName($entity);
        $keys = $this->recordExistence->keys($definition, $records, $context?->getVersionId() ?? Defaults::LIVE_VERSION);

        $needsCreate = \in_array(null, $keys, true);
        $keys = array_filter($keys);

        if ($keys === []) {
            return [$needsCreate, false];
        }

        if ($context !== null && $context->isAllowed($entity . ':create') === $context->isAllowed($entity . ':update')) {
            return [true, true];
        }

        $distinct = array_unique(array_map(static fn (McpRecordKey $key): string => $key->toString(), $keys));
        $needsUpdate = \count($distinct) < \count($keys);
        foreach ($this->recordExistence->exist($definition, $keys, $context ?? Context::createCLIContext()) as $stored) {
            if ($stored) {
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
                $payload = \is_array($operation['payload'] ?? null) ? $operation['payload'] : [];
                foreach ($this->resolvedPayload($entity, $operation['key'] ?? null, $payload, $context) as $record) {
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
                foreach ($this->dalPrivileges($entity, [$needs]) as $privilege) {
                    $privileges[] = $privilege;
                }
            }
        }

        return array_values(array_unique($privileges));
    }

    /**
     * The payload of a sync operation with the foreign key resolvers replaced by the ids they stand for, as
     * SyncService resolves them before it writes. An `"id": {"resolver": "product.number", "value": "SW1"}` can name a
     * stored record, which the DAL then updates, so the record is only classified correctly once it is resolved.
     *
     * A caller that holds both `create` and `update` needs no resolution. A caller that holds neither gets its resolved
     * records named with both, as recordOperations() does for any record with a key. A payload the resolver rejects
     * stays as it is: its records need `create`, and SyncService refuses the operation afterwards.
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    private function resolvedPayload(string $entity, mixed $key, array $payload, ?Context $context): array
    {
        if ($this->fkResolver === null || !$this->hasResolver($payload)) {
            return $payload;
        }

        if ($context !== null && $context->isAllowed($entity . ':create') && $context->isAllowed($entity . ':update')) {
            return $payload;
        }

        try {
            /** @var array<int, array<string, mixed>> $payload */
            return $this->fkResolver->resolve(\is_scalar($key) ? (string) $key : 'operation', $entity, $payload);
        } catch (HttpException) {
            return $payload;
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function hasResolver(array $payload): bool
    {
        foreach ($payload as $record) {
            if (!\is_array($record)) {
                return false;
            }

            foreach ($record as $value) {
                if (\is_array($value) && isset($value['resolver'], $value['value'])) {
                    return true;
                }
            }
        }

        return false;
    }
}
