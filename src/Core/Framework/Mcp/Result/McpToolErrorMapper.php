<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Result;

use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidForeignKeyReferenceException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\FieldException\WriteFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolationException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Turns an exception of a tool call into a {@see McpToolError} with a stable code and, where the exception
 * says so, the pointer to the field and the index of the record. Used by {@see McpToolResultReferenceHandler}
 * for every exception a tool does not handle itself, and by tools that report a partial success.
 *
 * Only what the DAL, Doctrine and Shopware's own exceptions say about the payload reaches the message: a
 * database error is described by its kind (not null, foreign key, unique key), never by the SQL message, which
 * names tables, columns and values. A database error has no pointer: it names the field of the failing row, which
 * can be a nested record whose path in the payload is unknown, so the field is only named in the message. The database exception itself is logged on the `mcp` channel. An exception
 * nothing is known about becomes {@see McpToolError::INTERNAL_ERROR} without its message, and is logged as well.
 *
 * A write that fails for several records or fields yields one error with the code
 * {@see McpToolError::WRITE_FAILED} and every failure under `details.violations`, with the scalar entries of its
 * own details such as `suggestion` or `reason`; a single failure is the error itself.
 */
#[Package('framework')]
final class McpToolErrorMapper
{
    /**
     * The most failures of a batch that are reported; the rest is counted in `details.totalViolations`.
     */
    public const MAX_VIOLATIONS = 50;

    private const INTERNAL_MESSAGE = 'The tool failed unexpectedly. The cause is in the server log, not in this message.';

    private const REQUIRED_VIOLATION_CODES = [
        NotBlank::IS_BLANK_ERROR,
        NotNull::IS_NULL_ERROR,
    ];

    /**
     * @internal
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly DefinitionInstanceRegistry $registry,
    ) {
    }

    /**
     * @param \Closure(string): array{0: int|null, 1: string|null, 2: array<string, mixed>}|null $locate Turns the path the DAL names a
     *                                                                                                   field by into the record index, the pointer inside the record and details of the error. A write that has
     *                                                                                                   its own path scheme, such as a batch of sync operations, supplies it; the default reads `/<record>/<pointer>`.
     */
    public function map(\Throwable $exception, ?\Closure $locate = null): McpToolError
    {
        return $this->combine($this->errors($exception, $locate));
    }

    /**
     * One failure is the error itself; several become one {@see McpToolError::WRITE_FAILED} that lists them
     * under `details.violations`.
     *
     * @param non-empty-list<McpToolError> $errors
     */
    public function combine(array $errors): McpToolError
    {
        if (\count($errors) === 1) {
            return $errors[0];
        }

        $violations = [];
        foreach (\array_slice($errors, 0, self::MAX_VIOLATIONS) as $error) {
            $violations[] = array_filter([
                'code' => $error->code,
                'message' => $error->message,
                'pointer' => $error->pointer,
                'recordIndex' => $error->recordIndex,
            ], static fn (mixed $value): bool => $value !== null) + $error->details;
        }

        $details = ['violations' => $violations];
        if (\count($errors) > self::MAX_VIOLATIONS) {
            $details['totalViolations'] = \count($errors);
        }

        return new McpToolError(
            \sprintf('%d errors while writing: %s', \count($errors), implode(' ', array_map(
                static fn (array $violation, int $index): string => \sprintf('%d. %s', $index + 1, $violation['message']),
                $violations,
                array_keys($violations),
            ))),
            McpToolError::WRITE_FAILED,
            $details,
        );
    }

    /**
     * An error whose message starts with where it happened, for example `record 1, /name: …`.
     *
     * @param array<string, mixed> $details
     */
    public function located(string $message, string $code, ?string $pointer, ?int $recordIndex = null, array $details = []): McpToolError
    {
        $operation = $details['operation'] ?? null;
        $location = array_filter([
            \is_string($operation) ? \sprintf('operation "%s"', $operation) : null,
            $recordIndex === null ? null : \sprintf('record %d', $recordIndex),
            $pointer,
        ], static fn (?string $part): bool => $part !== null);

        return new McpToolError(
            $location === [] ? $message : \sprintf('%s: %s', implode(', ', $location), $message),
            $code,
            $details,
            $pointer,
            $recordIndex,
        );
    }

    /**
     * @return non-empty-list<McpToolError>
     */
    private function errors(\Throwable $exception, ?\Closure $locate): array
    {
        if ($exception instanceof WriteException) {
            $errors = [];
            foreach ($exception->getExceptions() as $inner) {
                array_push($errors, ...$this->errors($inner, $locate));
            }

            return $errors === [] ? [$this->internal($exception)] : $errors;
        }

        if ($exception instanceof WriteConstraintViolationException) {
            if ($exception instanceof InvalidForeignKeyReferenceException) {
                // Its violations carry the SQL message, which the client does not get.
                $this->logDatabaseConstraint($exception);
            }

            return $this->violations($exception, $locate);
        }

        if ($exception instanceof RestrictDeleteViolationException) {
            return [new McpToolError($exception->getMessage(), McpToolError::DELETE_RESTRICTED, ['usages' => $exception->getParameters()['usages'] ?? []])];
        }

        if ($exception instanceof ConstraintViolationException) {
            $this->logDatabaseConstraint($exception);

            return [$this->databaseConstraint($exception)];
        }

        if ($exception instanceof WriteFieldException && $exception instanceof ShopwareHttpException) {
            [$recordIndex, $pointer, $details] = $this->locate($exception->getPath(), $locate);

            return [$this->located($exception->getMessage(), McpToolError::VALIDATION_FAILED, $pointer, $recordIndex, $details)];
        }

        if ($exception instanceof MissingPrivilegeException) {
            return [$this->missingPrivilege($exception)];
        }

        if ($exception instanceof McpException && $exception->getErrorCode() === McpException::DRY_RUN_ROLLBACK_FAILED) {
            // The message is the one for the client, the cause (which can carry SQL) is only logged.
            $this->logger->error('An MCP dry run could not be rolled back.', ['exception' => $exception]);

            return [new McpToolError($exception->getMessage(), McpToolError::INTERNAL_ERROR)];
        }

        if ($exception instanceof ShopwareHttpException && $exception->getStatusCode() < 500 && !str_contains($exception->getMessage(), 'SQLSTATE')) {
            return [new McpToolError($exception->getMessage(), McpToolError::TOOL_ERROR, ['errorCode' => $exception->getErrorCode()])];
        }

        return [$this->internal($exception)];
    }

    /**
     * @return non-empty-list<McpToolError>
     */
    private function violations(WriteConstraintViolationException $exception, ?\Closure $locate): array
    {
        $errors = [];
        foreach ($exception->getViolations() as $violation) {
            [$recordIndex, $pointer, $details] = $this->locate($exception->getPath() . $violation->getPropertyPath(), $locate);

            if ($exception instanceof InvalidForeignKeyReferenceException) {
                // The database names the field of the failing row, which can be a nested record, so its property is
                // no pointer into the written record, and the record is unknown for the same reason. The message names
                // the field and its entity instead. What the caller located by the path alone, such as the operation of
                // a sync call, stays in the details.
                $errors[] = $this->located($this->referenceMessage($violation->getParameters()), McpToolError::REFERENCE_NOT_FOUND, null, null, $details);

                continue;
            }

            $code = \in_array($violation->getCode(), self::REQUIRED_VIOLATION_CODES, true)
                ? McpToolError::REQUIRED_FIELD_MISSING
                : McpToolError::VALIDATION_FAILED;

            $errors[] = $this->located((string) $violation->getMessage(), $code, $pointer, $recordIndex, $details);
        }

        return $errors === [] ? [$this->internal($exception)] : $errors;
    }

    private function databaseConstraint(ConstraintViolationException $exception): McpToolError
    {
        $message = $exception->getMessage();

        if ($exception instanceof NotNullConstraintViolationException) {
            $column = preg_match('/Column \'([^\']+)\' cannot be null|Field \'([^\']+)\' doesn\'t have a default value/', $message, $matches) === 1
                ? ($matches[2] ?? $matches[1])
                : null;

            return new McpToolError(
                $column === null ? 'A value is required.' : \sprintf('A value is required for the field "%s".', $this->propertyName($column)),
                McpToolError::REQUIRED_FIELD_MISSING,
            );
        }

        if ($exception instanceof UniqueConstraintViolationException) {
            $field = $this->uniqueKeyField($message);

            return new McpToolError(
                $field === null
                    ? 'A record with the same value already exists.'
                    : \sprintf('A record with the same value of the field "%s" on "%s" already exists.', $field[1], $field[0]),
                McpToolError::DUPLICATE_VALUE,
            );
        }

        if ($exception instanceof ForeignKeyConstraintViolationException) {
            if (str_contains($message, 'Cannot delete or update a parent row')) {
                return new McpToolError('The record is still referenced by other records.', McpToolError::DELETE_RESTRICTED);
            }

            return new McpToolError('A referenced record does not exist.', McpToolError::REFERENCE_NOT_FOUND);
        }

        return new McpToolError('A database constraint was violated.', McpToolError::WRITE_FAILED);
    }

    /**
     * Unique keys are named `uniq.<table>.<column>`, which MySQL prefixes with the table. Many older ones omit the
     * table or name a different column, so the field is only named when the DAL knows that column of that table.
     * It is no pointer: the table can be the one of a nested record, whose path in the payload is unknown.
     *
     * @return array{0: string, 1: string}|null the entity and the property of the field
     */
    private function uniqueKeyField(string $message): ?array
    {
        if (preg_match('/for key \'(?:[a-z0-9_]+\\.)?uniq\\.([a-z0-9_]+)\\.([a-z0-9_]+)\'/i', $message, $matches) !== 1) {
            return null;
        }

        try {
            $field = $this->registry->getByEntityName($matches[1])->getFields()->getByStorageName($matches[2]);
        } catch (\Throwable) {
            return null;
        }

        return $field === null ? null : [$matches[1], $field->getPropertyName()];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function referenceMessage(array $parameters): string
    {
        $field = $parameters['{{ field }}'] ?? null;
        $entity = $parameters['{{ entity }}'] ?? null;
        $reference = $parameters['{{ reference }}'] ?? null;

        if (!\is_string($field) || !\is_string($entity) || !\is_string($reference)) {
            return 'A referenced entity or version does not exist.';
        }

        return \sprintf('The field "%s" on "%s" references a missing "%s" entity or version.', $field, $entity, $reference);
    }

    /**
     * The same error as `McpToolResponse::missingPrivilegesResult()`, with the privileges in `details.privileges`.
     * The exception only carries the privileges in its JSON message.
     */
    private function missingPrivilege(MissingPrivilegeException $exception): McpToolError
    {
        $decoded = json_decode($exception->getMessage(), true);
        $privileges = \is_array($decoded) && \is_array($decoded['missingPrivileges'] ?? null)
            ? array_values(array_filter($decoded['missingPrivileges'], \is_string(...)))
            : [];

        if ($privileges === []) {
            return new McpToolError('Missing privilege.', McpToolError::MISSING_PRIVILEGE);
        }

        return new McpToolError(
            \sprintf('Missing privilege: %s', implode(', ', $privileges)),
            McpToolError::MISSING_PRIVILEGE,
            ['privileges' => $privileges],
        );
    }

    /**
     * The client only learns the kind of the constraint, so the SQL message and the trace are kept in the log.
     */
    private function logDatabaseConstraint(\Throwable $exception): void
    {
        $this->logger->error('An MCP tool write failed on a database constraint.', ['exception' => $exception]);
    }

    private function internal(\Throwable $exception): McpToolError
    {
        $this->logger->error('An MCP tool failed with an unexpected exception.', ['exception' => $exception]);

        return new McpToolError(self::INTERNAL_MESSAGE, McpToolError::INTERNAL_ERROR);
    }

    /**
     * @param \Closure(string): array{0: int|null, 1: string|null, 2: array<string, mixed>}|null $locate
     *
     * @return array{0: int|null, 1: string|null, 2: array<string, mixed>}
     */
    private function locate(string $path, ?\Closure $locate): array
    {
        if ($locate !== null) {
            return $locate($path);
        }

        [$recordIndex, $pointer] = $this->splitPath($path);

        return [$recordIndex, $pointer, []];
    }

    /**
     * The DAL names a field by its path from the payload, `/0/prices/0/price`: the index of the record, then
     * the pointer inside it.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function splitPath(string $path): array
    {
        if (preg_match('#^/(\d+)(/.*)?\z#', $path, $matches) === 1) {
            return [(int) $matches[1], ($matches[2] ?? '') === '' ? null : $matches[2]];
        }

        return [null, $path === '' ? null : $path];
    }

    private function propertyName(string $column): string
    {
        return lcfirst(str_replace('_', '', ucwords($column, '_')));
    }
}
