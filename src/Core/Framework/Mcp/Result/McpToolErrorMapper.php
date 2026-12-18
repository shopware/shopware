<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Result;

use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Checkout\Shipping\ShippingException;
use Shopware\Core\Content\ImportExport\ImportExportException;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidForeignKeyReferenceException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\FieldException\WriteFieldException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolationException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Exception\McpDryRunRollbackFailedException;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException as RequestConstraintViolationException;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintViolationInterface;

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
        // The codes of a request validation, see RequestConstraintViolationException::mapErrorCodes()
        'VIOLATION::IS_BLANK_ERROR',
        'VIOLATION::IS_NULL_ERROR',
    ];

    /**
     * Error codes of exceptions the DAL makes of a duplicate unique key without keeping the database exception.
     * One that keeps it is recognised by it, see {@see self::isDuplicate()}.
     */
    private const DUPLICATE_ERROR_CODES = [
        PaymentException::PAYMENT_METHOD_DUPLICATE_TECHNICAL_NAME,
        ShippingException::SHIPPING_METHOD_DUPLICATE_TECHNICAL_NAME,
        ImportExportException::DUPLICATE_TECHNICAL_NAME,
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
     * @param string|null $toolName logged next to the exception, so the log names the tool that failed
     * @param \Closure(string): array{0: int|null, 1: string|null, 2: array<string, mixed>}|null $locate Turns the path the DAL names a
     *                                                                                                   field by into the record index, the pointer inside the record and details of the error. A write that has
     *                                                                                                   its own path scheme, such as a batch of sync operations, supplies it; the default reads `/<record>/<pointer>`.
     */
    public function map(\Throwable $exception, ?string $toolName = null, ?\Closure $locate = null): McpToolError
    {
        return $this->combine($this->errors($exception, $locate, $toolName === null ? [] : ['name' => $toolName]));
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
     * @param array<string, string> $logContext
     *
     * @return non-empty-list<McpToolError>
     */
    private function errors(\Throwable $exception, ?\Closure $locate, array $logContext): array
    {
        if ($exception instanceof WriteException) {
            $errors = [];
            foreach ($exception->getExceptions() as $inner) {
                array_push($errors, ...$this->errors($inner, $locate, $logContext));
            }

            return $errors === [] ? [$this->internal($exception, $logContext)] : $errors;
        }

        if ($exception instanceof WriteConstraintViolationException) {
            if ($exception instanceof InvalidForeignKeyReferenceException) {
                // Its violations carry the SQL message, which the client does not get. The message of the
                // exception only counts them, so they are logged with it.
                $this->logDatabaseConstraint($exception, $logContext + ['violations' => array_map(
                    static fn (ConstraintViolationInterface $violation): string => (string) $violation->getMessage(),
                    iterator_to_array($exception->getViolations(), false),
                )]);
            }

            return $this->violations($exception, $locate, $logContext);
        }

        if ($exception instanceof RequestConstraintViolationException) {
            return $this->requestViolations($exception, $logContext);
        }

        if ($exception instanceof RestrictDeleteViolationException) {
            return [new McpToolError($exception->getMessage(), McpToolError::DELETE_RESTRICTED, ['usages' => $exception->getParameters()['usages'] ?? []])];
        }

        if ($exception instanceof ConstraintViolationException) {
            $this->logDatabaseConstraint($exception, $logContext);

            return [$this->databaseConstraint($exception)];
        }

        if ($exception instanceof WriteFieldException && $exception instanceof ShopwareHttpException) {
            [$recordIndex, $pointer, $details] = $this->locate($exception->getPath(), $locate);

            return [$this->located($exception->getMessage(), McpToolError::VALIDATION_FAILED, $pointer, $recordIndex, $details)];
        }

        if ($exception instanceof MissingPrivilegeException) {
            return [$this->missingPrivilege($exception)];
        }

        if ($exception instanceof McpDryRunRollbackFailedException) {
            // The message is the one for the client, the causes (which can carry SQL) are only logged. A failure of
            // the operation is often why the rollback failed, so it is logged as well.
            $this->logger->error('An MCP dry run could not be rolled back.', $logContext + ['exception' => $exception]);
            $operationException = $exception->getOperationException();
            if ($operationException !== null) {
                $this->logger->error('The operation of the MCP dry run failed before its rollback failed.', $logContext + ['exception' => $operationException]);
            }

            return [new McpToolError($exception->getMessage(), McpToolError::INTERNAL_ERROR)];
        }

        if ($exception instanceof ShopwareHttpException && $exception->getStatusCode() < 500 && !str_contains($exception->getMessage(), 'SQLSTATE')) {
            $code = $this->isDuplicate($exception) ? McpToolError::DUPLICATE_VALUE : McpToolError::TOOL_ERROR;

            return [new McpToolError($exception->getMessage(), $code, ['errorCode' => $exception->getErrorCode()])];
        }

        // The DAL denies the write of a protected entity, such as `notification`, with Symfony's exception. Its
        // message names the entity and the scope.
        if ($exception instanceof AccessDeniedHttpException && !str_contains($exception->getMessage(), 'SQLSTATE')) {
            return [new McpToolError($exception->getMessage(), McpToolError::MISSING_PRIVILEGE)];
        }

        return [$this->internal($exception, $logContext)];
    }

    /**
     * The DAL turns a duplicate unique key of some entities into an exception of their domain, such as a taken
     * product number or currency ISO code. Most keep the database exception as a previous one.
     */
    private function isDuplicate(ShopwareHttpException $exception): bool
    {
        if (\in_array($exception->getErrorCode(), self::DUPLICATE_ERROR_CODES, true)) {
            return true;
        }

        for ($previous = $exception->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            if ($previous instanceof UniqueConstraintViolationException) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $logContext
     *
     * @return non-empty-list<McpToolError>
     */
    private function violations(WriteConstraintViolationException $exception, ?\Closure $locate, array $logContext): array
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

        return $errors === [] ? [$this->internal($exception, $logContext)] : $errors;
    }

    /**
     * A Store API route validates its request with the DataValidator, whose property paths point into the request
     * data, `/email` or `/billingAddress/street`. There is no batch, so there is no record index.
     *
     * @param array<string, string> $logContext
     *
     * @return non-empty-list<McpToolError>
     */
    private function requestViolations(RequestConstraintViolationException $exception, array $logContext): array
    {
        $errors = [];
        foreach ($exception->getViolations() as $violation) {
            $path = trim($violation->getPropertyPath(), '/');

            $errors[] = $this->located(
                (string) $violation->getMessage(),
                \in_array($violation->getCode(), self::REQUIRED_VIOLATION_CODES, true) ? McpToolError::REQUIRED_FIELD_MISSING : McpToolError::VALIDATION_FAILED,
                $path === '' ? null : '/' . $path,
            );
        }

        return $errors === [] ? [$this->internal($exception, $logContext)] : $errors;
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
        // AclWriteValidator lists a privilege once per write command, so a batch repeats it.
        $privileges = \is_array($decoded) && \is_array($decoded['missingPrivileges'] ?? null)
            ? array_values(array_unique(array_filter($decoded['missingPrivileges'], \is_string(...))))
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
     *
     * @param array<string, mixed> $logContext
     */
    private function logDatabaseConstraint(\Throwable $exception, array $logContext): void
    {
        $this->logger->error('An MCP tool write failed on a database constraint.', $logContext + ['exception' => $exception]);
    }

    /**
     * @param array<string, string> $logContext
     */
    private function internal(\Throwable $exception, array $logContext): McpToolError
    {
        $this->logger->error('An MCP tool failed with an unexpected exception.', $logContext + ['exception' => $exception]);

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
     * the pointer inside it. A validator that runs after the write, such as the one of languages, names the
     * field by the id of its record instead, `/<languageId>/translationCodeId`. That is no pointer into the
     * payload, so it is left out, and the message names the record.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function splitPath(string $path): array
    {
        if (preg_match('#^/(\d+)(/.*)?\z#', $path, $matches) === 1) {
            return [(int) $matches[1], ($matches[2] ?? '') === '' ? null : $matches[2]];
        }

        if (preg_match('#^/([^/]+)#', $path, $matches) === 1 && Uuid::isValid($matches[1])) {
            return [null, null];
        }

        return [null, $path === '' ? null : $path];
    }

    private function propertyName(string $column): string
    {
        return lcfirst(str_replace('_', '', ucwords($column, '_')));
    }
}
