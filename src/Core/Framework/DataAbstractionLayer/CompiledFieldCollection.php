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

    private ?self $basicFields = null;

    /**
     * @var array<class-string<Flag>, self>
     */
    private array $filteredByFlag = [];

    /**
     * @var array<class-string, static>
     */
    private array $filteredByInstance = [];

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
        $this->resetFilterCaches();
        parent::__clone();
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

        $this->resetFilterCaches();
    }

    public function set($key, $element): void
    {
        parent::set($key, $element);
        $this->resetFilterCaches();
    }

    public function clear(): void
    {
        parent::clear();
        $this->mappedByStorageName = [];
        $this->childrenAssociationField = null;
        $this->translatedFields = [];
        $this->extensionFields = [];
        $this->resetFilterCaches();
    }

    public function sort(\Closure $closure): void
    {
        parent::sort($closure);
        $this->resetFilterCaches();
    }

    public function sortBy(\Closure $compute, int $flags = \SORT_REGULAR): void
    {
        parent::sortBy($compute, $flags);
        $this->resetFilterCaches();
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
        if (isset($this->mappedByStorageName[$fieldName])) {
            unset($this->mappedByStorageName[$fieldName]);
        }

        if (isset($this->elements[$fieldName])) {
            $field = $this->elements[$fieldName];
            if ($field instanceof StorageAware) {
                unset($this->mappedByStorageName[$field->getStorageName()]);
            }
            unset($this->translatedFields[$fieldName], $this->extensionFields[$fieldName]);
            if ($this->childrenAssociationField === $field) {
                $this->childrenAssociationField = null;
            }
        }

        parent::remove($fieldName);
        $this->resetFilterCaches();
    }

    public function get($propertyName): ?Field
    {
        return $this->elements[$propertyName] ?? null;
    }

    public function getBasicFields(): self
    {
        $this->basicFields ??= $this->filter(
            static function (Field $field): bool {
                if ($field instanceof AssociationField) {
                    return $field->getAutoload();
                }

                return true;
            }
        );

        return $this->shallowCopy($this->basicFields);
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
        $this->filteredByFlag[$flagClass] ??= $this->filter(static fn (Field $field): bool => $field->is($flagClass));

        return $this->shallowCopy($this->filteredByFlag[$flagClass]);
    }

    /**
     * @param class-string $class
     */
    public function filterInstance(string $class): static
    {
        $this->filteredByInstance[$class] ??= parent::filterInstance($class);

        return $this->shallowCopy($this->filteredByInstance[$class]);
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

    private function shallowCopy(self $source): static
    {
        $copy = $this->createNew();
        $copy->elements = $source->elements;
        $copy->mappedByStorageName = $source->mappedByStorageName;
        $copy->childrenAssociationField = $source->childrenAssociationField;
        $copy->translatedFields = $source->translatedFields;
        $copy->extensionFields = $source->extensionFields;

        return $copy;
    }

    private function resetFilterCaches(): void
    {
        $this->basicFields = null;
        $this->filteredByFlag = [];
        $this->filteredByInstance = [];
    }
}
