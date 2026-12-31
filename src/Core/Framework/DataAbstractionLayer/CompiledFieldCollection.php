<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer;

use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ChildrenAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Flag;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
class CompiledFieldCollection extends FieldCollection
{
    /**
     * @var array<string, Field>
     */
    protected array $mappedByStorageName = [];

    private ?ChildrenAssociationField $childrenAssociationField = null;

    /**
     * @var array<string, TranslatedField>
     */
    private array $translatedFields = [];

    /**
     * @var array<string, Field>
     */
    private array $extensionFields = [];

    /**
     * @var array<string, Field>|null
     */
    private ?array $basicFields = null;

    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        iterable $elements = []
    ) {
        foreach ($elements as $element) {
            $this->addField($element);
        }
    }

    public function __clone()
    {
        parent::__clone();
        $this->basicFields = null;
    }

    /**
     * @param Field $field
     */
    public function add($field): void
    {
        if (!$field->isCompiled()) {
            throw new \BadMethodCallException('This action is not recommended if you still need to compile the field');
        }
        $this->addField($field);
    }

    public function addNewField(Field $field): void
    {
        $field->compile($this->registry);
        $this->addField($field);
    }

    public function addField(Field $field): void
    {
        $this->basicFields = null;
        $this->elements[$field->getPropertyName()] = $field;

        if ($field instanceof StorageAware && !$field->getFlag(Runtime::class)) {
            $this->mappedByStorageName[$field->getStorageName()] = $field;
        }

        if ($field instanceof ChildrenAssociationField) {
            $this->childrenAssociationField = $field;
        }

        if ($field instanceof TranslatedField) {
            $this->translatedFields[$field->getPropertyName()] = $field;
        }

        if ($field->is(Extension::class)) {
            $this->extensionFields[$field->getPropertyName()] = $field;
        }
    }

    /**
     * @return array<string, TranslatedField>
     */
    public function getTranslatedFields(): array
    {
        return $this->translatedFields;
    }

    /**
     * @return array<string, Field>
     */
    public function getExtensionFields(): array
    {
        return $this->extensionFields;
    }

    /**
     * @param string $fieldName
     *
     * @internal
     */
    public function remove($fieldName): void
    {
        $this->basicFields = null;
        if (isset($this->mappedByStorageName[$fieldName])) {
            unset($this->mappedByStorageName[$fieldName]);
        }

        parent::remove($fieldName);
    }

    public function set($key, $element): void
    {
        $this->basicFields = null;

        parent::set($key, $element);
    }

    public function clear(): void
    {
        $this->basicFields = null;

        parent::clear();
    }

    public function sort(\Closure $closure): void
    {
        $this->basicFields = null;

        parent::sort($closure);
    }

    public function sortBy(\Closure $compute, int $flags = \SORT_REGULAR): void
    {
        $this->basicFields = null;

        parent::sortBy($compute, $flags);
    }

    public function get($propertyName): ?Field
    {
        return $this->elements[$propertyName] ?? null;
    }

    public function getBasicFields(): self
    {
        return $this->createNew($this->getBasicFieldsMap());
    }

    /**
     * @internal
     *
     * @return array<string, Field>
     */
    public function getBasicFieldsMap(): array
    {
        if ($this->basicFields === null) {
            $fields = [];
            foreach ($this->elements as $field) {
                if ($field instanceof AssociationField && !$field->getAutoload()) {
                    continue;
                }

                $fields[$field->getPropertyName()] = $field;
            }

            $this->basicFields = $fields;
        }

        return $this->basicFields;
    }

    public function getByStorageName(string $storageName): ?Field
    {
        return $this->mappedByStorageName[$storageName] ?? null;
    }

    /**
     * @param class-string<Flag> $flagClass
     */
    public function filterByFlag(string $flagClass): self
    {
        return $this->filter(static fn (Field $field): bool => $field->is($flagClass));
    }

    public function getChildrenAssociationField(): ?ChildrenAssociationField
    {
        return $this->childrenAssociationField;
    }

    public function getApiAlias(): string
    {
        return 'dal_compiled_field_collection';
    }

    protected function getExpectedClass(): ?string
    {
        return Field::class;
    }

    protected function createNew(iterable $elements = []): static
    {
        return new static($this->registry, $elements);
    }
}
