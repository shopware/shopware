<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\ApiDefinition;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Choice;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Computed;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FieldEnumProviderInterface;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Single source for the allowed values and the read-only state of an entity field.
 * The OpenAPI schema builder and the MCP entity schema both read them from here, so the
 * two cannot disagree.
 */
#[Package('framework')]
class FieldConstraintResolver
{
    /**
     * @param iterable<FieldEnumProviderInterface> $enumProviders
     */
    public function __construct(private readonly iterable $enumProviders = [])
    {
    }

    /**
     * Returns the `Choice` flag values plus the values of every enum provider that supports the field,
     * or null when the field has none. JSON fields never carry allowed values.
     *
     * A list is strict only when the `Choice` flag says so. Provider values are extension points
     * and never make a list strict.
     */
    public function getAllowedValues(string $entityName, Field $field): ?FieldAllowedValues
    {
        if ($field instanceof JsonField) {
            return null;
        }

        $values = [];
        $strict = false;

        $choice = $field->getFlag(Choice::class);
        if ($choice instanceof Choice) {
            $values = $choice->getChoices();
            $strict = $choice->isStrict();
        }

        foreach ($this->enumProviders as $enumProvider) {
            if (!$enumProvider->isSupported($entityName, $field->getPropertyName())) {
                continue;
            }

            $values = array_merge($values, $enumProvider->getChoices());
        }

        $values = array_values(array_unique($values, \SORT_REGULAR));

        if ($values === []) {
            return null;
        }

        return new FieldAllowedValues($values, $strict);
    }

    /**
     * A field is read-only for API users when it is write-protected for the user scope
     * or is one of the timestamps the DAL maintains. `Computed` and `Runtime` fields are read-only too,
     * as the DAL never writes them.
     */
    public function isReadOnly(Field $field): bool
    {
        if (\in_array($field->getPropertyName(), ['createdAt', 'updatedAt'], true)) {
            return true;
        }

        if ($field->is(Computed::class) || $field->is(Runtime::class)) {
            return true;
        }

        $writeProtection = $field->getFlag(WriteProtected::class);

        return $writeProtection instanceof WriteProtected && !$writeProtection->isAllowed(Context::USER_SCOPE);
    }
}
