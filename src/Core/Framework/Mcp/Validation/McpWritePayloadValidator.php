<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Validation;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Computed;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Suggestion\McpNameSuggester;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Mcp\Write\McpRecordKey;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * Checks the keys of a write payload against the entity definition before anything is written, so a typo or
 * a field the agent cannot set fails the call instead of being dropped silently. The DAL ignores a key it
 * does not know and reports a write-protected field only when the write itself runs, so the Admin API and
 * the Sync API keep their behaviour and this check lives in the MCP layer only.
 *
 * - An unknown key is {@see McpToolError::UNKNOWN_FIELD}, with the writable field the agent most likely meant as
 *   `details.suggestion`, ranked by {@see McpNameSuggester}. A field the record already sets is never suggested.
 * - A field the payload cannot set is {@see McpToolError::READ_ONLY_FIELD}, with `details.reason`: it is
 *   write-protected for the scope of the context the write runs with, computed, filled at runtime, or a
 *   timestamp the DAL maintains. `updatedAt` is always one. `createdAt` is one on a record that exists, where the
 *   DAL drops it, and accepted on a record that is created, where the DAL stores it. Only a top-level record has
 *   its existence looked up, by its full primary key and version with {@see McpRecordExistence}, and only when a
 *   record of the write carries a `createdAt`. The `createdAt` of a nested record is always rejected. A record
 *   whose key an earlier record of the same write already carries is an update, as the DAL sees the queued insert,
 *   so its `createdAt` is rejected too.
 *
 * It descends into association payloads: to-one, to-many and many-to-many, `{"id": …}` references included,
 * and into `translations`, in the list form and keyed by language id or locale. A translated field is accepted
 * on the entity itself and inside `translations`. The content of a JSON field such as `customFields` is not
 * validated. Every failure of the payload is reported, so the agent can fix them in one go.
 */
#[Package('framework')]
final class McpWritePayloadValidator
{
    public const REASON_WRITE_PROTECTED = 'write_protected';

    public const REASON_COMPUTED = 'computed';

    public const REASON_RUNTIME = 'runtime';

    public const REASON_TIMESTAMP = 'timestamp';

    /**
     * @internal
     */
    public function __construct(
        private readonly McpToolErrorMapper $errorMapper,
        private readonly McpRecordExistence $recordExistence,
    ) {
    }

    /**
     * @param array<array-key, mixed> $records the records of the write; the position in the array is the record index
     *
     * @return McpToolError|null null when every key is writable, else one error for all failures, see {@see McpToolErrorMapper::combine()}
     */
    public function validate(EntityDefinition $definition, array $records, Context $context): ?McpToolError
    {
        $errors = $this->errors($definition, $records, $context);

        return $errors === [] ? null : $this->errorMapper->combine($errors);
    }

    /**
     * The failures of {@see self::validate()} one by one, for a caller that collects those of several writes
     * before it combines them, such as a batch of sync operations.
     *
     * @param array<array-key, mixed> $records the records of the write; the position in the array is the record index
     * @param array<string, true> $seen the keys of the records an earlier write of the same call already carries, which the
     *                                  DAL sees as queued inserts; the keys of these records are added to it, so a caller
     *                                  with several writes in one transaction passes the same array to each of them
     *
     * @return list<McpToolError>
     */
    public function errors(EntityDefinition $definition, array $records, Context $context, array &$seen = []): array
    {
        $errors = [];
        $keys = $this->recordExistence->keys($definition, $records, $context->getVersionId());
        $existing = $this->existing($definition, $records, $keys, $context);

        foreach ($records as $index => $record) {
            if (!\is_array($record)) {
                // Not a record: the DAL reports it with the position.
                continue;
            }

            $key = $keys[$index] ?? null;
            $creates = $existing !== null && !($existing[$index] ?? false);
            if ($key !== null) {
                // The DAL looks a record up among the commands it already queued: a second record with the key of
                // the first one updates it, and the DAL drops its `createdAt`.
                $creates = $creates && !isset($seen[$key->toString()]);
                $seen[$key->toString()] = true;
            }

            $this->validateRecord($definition, $record, $context, '', \is_int($index) ? $index : null, $errors, $creates);
        }

        return $errors;
    }

    /**
     * Whether each top-level record is stored, looked up with {@see McpRecordExistence} only when a record carries a
     * `createdAt`, the one key whose verdict depends on it. The DAL merges `extensions` into the record, so a
     * `createdAt` inside it counts. A record without a complete primary key is created. The records of a definition
     * whose primary key is not made of ids cannot be looked up: they count as existing, so their `createdAt` is
     * rejected.
     *
     * @param array<array-key, mixed> $records
     * @param array<array-key, McpRecordKey|null> $keys the key of every record, see {@see McpRecordExistence::keys()}
     *
     * @return array<array-key, bool>|null whether the record is stored, by its index; null when it is not known
     */
    private function existing(EntityDefinition $definition, array $records, array $keys, Context $context): ?array
    {
        $lookup = [];
        $needed = false;

        foreach ($records as $index => $record) {
            if (!\is_array($record) || !$this->carriesKey($record, 'createdAt')) {
                continue;
            }

            $needed = true;
            if (($keys[$index] ?? null) !== null) {
                $lookup[$index] = $keys[$index];
            }
        }

        if (!$needed) {
            return [];
        }

        if (!$this->recordExistence->identifies($definition)) {
            return null;
        }

        return $lookup === [] ? [] : $this->recordExistence->exist($definition, $lookup, $context);
    }

    /**
     * @param array<array-key, mixed> $record
     */
    private function carriesKey(array $record, string $key): bool
    {
        if (\array_key_exists($key, $record)) {
            return true;
        }

        return \is_array($record['extensions'] ?? null) && $this->carriesKey($record['extensions'], $key);
    }

    /**
     * @param array<array-key, mixed> $record
     * @param list<McpToolError> $errors
     * @param bool $creates whether the record is created by the write, which is when the DAL stores its `createdAt`
     * @param list<string> $siblings the keys of the record that holds this one, which the DAL merges it into
     */
    private function validateRecord(EntityDefinition $definition, array $record, Context $context, string $path, ?int $recordIndex, array &$errors, bool $creates = false, array $siblings = []): void
    {
        $keys = [...$siblings, ...array_map(strval(...), array_keys($record))];

        foreach ($record as $key => $value) {
            $name = (string) $key;
            $pointer = $path . '/' . $this->escape($name);
            $field = $definition->getFields()->get($name);

            if ($field === null) {
                if ($name === 'extensions' && \is_array($value)) {
                    // The DAL merges the content of `extensions` into the record before it writes it.
                    $this->validateRecord($definition, $value, $context, $pointer, $recordIndex, $errors, $creates, $keys);

                    continue;
                }

                $errors[] = $this->unknownField($definition, $name, $keys, $pointer, $recordIndex, $context);

                continue;
            }

            $reason = $this->readOnlyReason($field, $context, $creates);
            if ($reason !== null) {
                $errors[] = $this->readOnlyField($definition, $name, $reason, $pointer, $recordIndex, $context);

                continue;
            }

            if ($field instanceof AssociationField && \is_array($value)) {
                $this->validateAssociation($field, $value, $context, $pointer, $recordIndex, $errors);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $value
     * @param list<McpToolError> $errors
     */
    private function validateAssociation(AssociationField $field, array $value, Context $context, string $pointer, ?int $recordIndex, array &$errors): void
    {
        if ($field instanceof ManyToOneAssociationField || $field instanceof OneToOneAssociationField) {
            // A list in place of a record is an error of the DAL, not of a field.
            if ($value === [] || !\array_is_list($value)) {
                $this->validateRecord($field->getReferenceDefinition(), $value, $context, $pointer, $recordIndex, $errors);
            }

            return;
        }

        $definition = $field instanceof ManyToManyAssociationField ? $this->linkedDefinition($field) : $field->getReferenceDefinition();

        foreach ($value as $key => $item) {
            if (\is_array($item)) {
                $this->validateRecord($definition, $item, $context, $pointer . '/' . $this->escape((string) $key), $recordIndex, $errors);
            }
        }
    }

    /**
     * The elements of a many-to-many field are records of the entity on the other side, a bare `{"id": …}`
     * links one. The DAL wraps them into a record of the mapping entity through the association that
     * points to that entity; without one, the elements are records of the mapping entity.
     */
    private function linkedDefinition(ManyToManyAssociationField $field): EntityDefinition
    {
        $mapping = $field->getMappingDefinition();

        foreach ($mapping->getFields()->filterInstance(ManyToOneAssociationField::class) as $association) {
            if ($association instanceof ManyToOneAssociationField && $association->getStorageName() === $field->getMappingReferenceColumn()) {
                return $field->getToManyReferenceDefinition();
            }
        }

        return $mapping;
    }

    /**
     * Mirrors what the DAL does when the field is written: the flag is checked against the scope of the context
     * the write runs with, so a field that only the system scope may set is read-only here, and one that the user
     * scope may set is not.
     *
     * @return self::REASON_*|null
     */
    private function readOnlyReason(Field $field, Context $context, bool $creates = false): ?string
    {
        if ($field->is(Runtime::class)) {
            return self::REASON_RUNTIME;
        }

        if ($field->is(Computed::class)) {
            return self::REASON_COMPUTED;
        }

        // The DAL stores a `createdAt` on create and drops it on update, `updatedAt` it always sets itself.
        if ($field instanceof UpdatedAtField || ($field instanceof CreatedAtField && !$creates)) {
            return self::REASON_TIMESTAMP;
        }

        $protection = $field->getFlag(WriteProtected::class);
        if ($protection instanceof WriteProtected && !$protection->isAllowed($context->getScope())) {
            return self::REASON_WRITE_PROTECTED;
        }

        return null;
    }

    /**
     * @param list<string> $taken the keys the record sets
     */
    private function unknownField(EntityDefinition $definition, string $name, array $taken, string $pointer, ?int $recordIndex, Context $context): McpToolError
    {
        $suggestion = $this->suggestion($definition, $name, $taken, $context);

        return $this->errorMapper->located(
            \sprintf('Unknown field "%s" on "%s".%s', $name, $definition->getEntityName(), $suggestion === null ? '' : \sprintf(' Did you mean "%s"?', $suggestion)),
            McpToolError::UNKNOWN_FIELD,
            $pointer,
            $recordIndex,
            $suggestion === null ? [] : ['suggestion' => $suggestion],
        );
    }

    /**
     * @param self::REASON_* $reason
     */
    private function readOnlyField(EntityDefinition $definition, string $name, string $reason, string $pointer, ?int $recordIndex, Context $context): McpToolError
    {
        $explanation = match ($reason) {
            self::REASON_RUNTIME => 'is filled at runtime and cannot be written',
            self::REASON_COMPUTED => 'is computed by the system and cannot be written',
            self::REASON_TIMESTAMP => 'is set by the system and cannot be written',
            self::REASON_WRITE_PROTECTED => \sprintf('is write-protected for the "%s" scope this tool writes with', $context->getScope()),
        };

        return $this->errorMapper->located(
            \sprintf('The field "%s" on "%s" %s.', $name, $definition->getEntityName(), $explanation),
            McpToolError::READ_ONLY_FIELD,
            $pointer,
            $recordIndex,
            ['reason' => $reason],
        );
    }

    /**
     * The writable field the agent most likely meant. A field the record already sets is no guess: `{"name": …,
     * "rate": …}` on a tax means its `taxRate`, not a second `name`.
     *
     * @param list<string> $taken
     */
    private function suggestion(EntityDefinition $definition, string $name, array $taken, Context $context): ?string
    {
        $fields = [];
        foreach ($definition->getFields() as $field) {
            if ($this->readOnlyReason($field, $context) === null && !\in_array($field->getPropertyName(), $taken, true)) {
                $fields[] = $field->getPropertyName();
            }
        }

        return McpNameSuggester::suggest($name, $fields);
    }

    private function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }
}
