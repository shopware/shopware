<?php declare(strict_types=1);

namespace Shopware\Core\Test\Integration\DataAbstractionLayer;

use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PasswordField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FieldSerializerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;

/**
 * Hashes passwords at the lowest bcrypt cost in the test environment.
 * At the PHP default cost one hash and one verification take about half a second together.
 *
 * @internal
 */
#[Package('framework')]
final class LowCostPasswordFieldSerializer implements FieldSerializerInterface
{
    public const HASH_OPTIONS = ['cost' => 4];

    /**
     * @var \WeakMap<PasswordField, PasswordField>
     */
    private \WeakMap $lowCostFields;

    public function __construct(private readonly FieldSerializerInterface $decorated)
    {
        $this->lowCostFields = new \WeakMap();
    }

    public function normalize(Field $field, array $data, WriteParameterBag $parameters): array
    {
        return $this->decorated->normalize($field, $data, $parameters);
    }

    public function encode(Field $field, EntityExistence $existence, KeyValuePair $data, WriteParameterBag $parameters): \Generator
    {
        yield from $this->decorated->encode($this->lowCostField($field), $existence, $data, $parameters);
    }

    public function decode(Field $field, mixed $value): mixed
    {
        return $this->decorated->decode($field, $value);
    }

    private function lowCostField(Field $field): Field
    {
        if (!$field instanceof PasswordField || $field->getAlgorithm() !== \PASSWORD_BCRYPT || $field->getHashOptions() !== []) {
            return $field;
        }

        // One copy per field: the decorated serializer caches the constraints by field instance.
        return $this->lowCostFields[$field] ??= (new PasswordField(
            $field->getStorageName(),
            $field->getPropertyName(),
            $field->getAlgorithm(),
            self::HASH_OPTIONS, // @phpstan-ignore argument.type (the declared type does not fit the named options of password_hash())
            $field->getFor(),
        ))->setFlags(...$field->getFlags());
    }
}
