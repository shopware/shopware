<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Privilege;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;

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
     */
    public function __construct(
        private readonly array $rules,
        private readonly AppMcpPrivilegeProvider $appPrivilegeProvider,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments the arguments of the call as the client sent them
     * @param bool $isAppTool whether the tool is an app tool, which declares its privileges in the app instead of on a class
     *
     * @return list<string> the privileges the call needs and the context lacks, empty if the call may run
     */
    public function missingPrivileges(Context $context, string $toolName, array $arguments, bool $isAppTool = false): array
    {
        $missing = [];

        foreach ($this->requiredPrivileges($toolName, $arguments, $isAppTool) as $privilege) {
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
    public function requiredPrivileges(string $toolName, array $arguments, bool $isAppTool = false): array
    {
        if ($isAppTool) {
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
            $operations = $this->operationsOfRecords($operations, $arguments[$rule['recordsArgument']] ?? null);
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
     * `create` is needed for a record without an `id`, `update` for one with an `id`. A call without records
     * still needs `create`, like the tool treated it before. Records that cannot be read need every operation,
     * the tool answers them with an invalid-arguments error afterwards.
     *
     * @param list<string> $operations
     *
     * @return list<string>
     */
    private function operationsOfRecords(array $operations, mixed $records): array
    {
        $decoded = \is_string($records) ? json_decode($records, true) : null;

        if (!\is_array($decoded)) {
            return $operations;
        }

        $needsCreate = false;
        $needsUpdate = false;

        foreach (\array_is_list($decoded) ? $decoded : [$decoded] as $record) {
            if (\is_array($record) && isset($record['id'])) {
                $needsUpdate = true;
            } else {
                $needsCreate = true;
            }
        }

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
     * The privileges of a batch: `delete` for a delete operation, `create` for an upsert record without an `id`
     * and `update` for one with an `id`, on the entity of each operation. An operation without an entity, or a
     * batch that is no valid JSON, names no privilege: the tool rejects it as invalid before it writes anything.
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

        $privileges = [];
        foreach ($decoded as $operation) {
            $entity = \is_array($operation) ? ($operation[$entityKey ?? 'entity'] ?? null) : null;
            if (!\is_string($entity) || $entity === '') {
                continue;
            }

            if (($operation['action'] ?? null) === 'delete') {
                $needed = ['delete'];
            } else {
                $rows = \is_array($operation['payload'] ?? null) ? $operation['payload'] : [];
                $needed = [];
                foreach ($rows as $row) {
                    $needed[] = \is_array($row) && isset($row['id']) ? 'update' : 'create';
                }
            }

            foreach (array_unique($needed) as $needs) {
                if (\in_array($needs, $operations, true)) {
                    $privileges[] = $entity . ':' . $needs;
                }
            }
        }

        return array_values(array_unique($privileges));
    }
}
