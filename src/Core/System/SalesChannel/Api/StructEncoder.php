<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Api;

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Content\Breadcrumb\Struct\Breadcrumb;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\SalesChannel\Entity\DefinitionRegistryChain;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Service\ResetInterface;

#[Package('framework')]
class StructEncoder implements ResetInterface
{
    /**
     * @var array<string, bool>
     */
    private array $protections = [];

    /**
     * @var ?array<string, string[]>
     */
    private ?array $blockedCustomFields = null;

    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionRegistryChain $registry,
        private readonly NormalizerInterface $serializer,
        private readonly Connection $connection
    ) {
    }

    public function reset(): void
    {
        $this->protections = [];
        $this->blockedCustomFields = null;
    }

    /**
     * @return array<array<string, mixed>|mixed>
     */
    public function encode(Struct $struct, ResponseFields $fields): array
    {
        $array = $this->serializer->normalize($struct);

        if (!\is_array($array)) {
            throw SalesChannelException::encodingInvalidStructException('Normalized struct must be an array');
        }

        return $this->loop($struct, $fields, $array);
    }

    /**
     * @param array<array-key, mixed> $array
     *
     * @return array<array<string, mixed>|mixed>
     */
    private function loop(Struct $struct, ResponseFields $fields, array $array): array
    {
        $data = $array;

        if ($struct instanceof AggregationResultCollection) {
            $mapped = [];
            foreach (\array_keys($struct->getElements()) as $index => $key) {
                if (!isset($data[$index]) || !\is_array($data[$index])) {
                    throw SalesChannelException::encodingMissingAggregationException($key, $index);
                }

                $entity = $struct->get($key);
                if (!$entity instanceof Struct) {
                    throw SalesChannelException::encodingInvalidStructException(\sprintf('Aggregation "%s" is not a valid struct', $key));
                }

                $mapped[$key] = $this->encodeStruct($entity, $fields, $data[$index]);
            }

            return $mapped;
        }

        if ($struct instanceof EntitySearchResult) {
            $data = $this->encodeStruct($struct, $fields, $data);

            if (isset($data['elements'])) {
                $entities = [];

                $elements = \array_values($struct->getEntities()->getElements());

                foreach (\array_values($data['elements']) as $index => $value) {
                    $entity = $elements[$index] ?? null;
                    if (!$entity instanceof Struct) {
                        throw SalesChannelException::encodingInvalidStructException(\sprintf('Entity at index "%d" is not a valid struct', $index));
                    }

                    $entities[] = $this->encodeStruct($entity, $fields, $value);
                }
                $data['elements'] = $entities;
            }

            return $data;
        }

        if ($struct instanceof ErrorCollection) {
            return array_map(static fn (Error $error): array => $error->jsonSerialize(), $struct->getElements());
        }

        if ($struct instanceof Collection) {
            $new = [];
            $elements = \array_values($struct->getElements());
            foreach ($data as $index => $value) {
                $structItem = $elements[$index] ?? null;
                if ($structItem instanceof Struct) {
                    $new[] = $this->encodeStruct($structItem, $fields, $value);
                }
            }

            return $new;
        }

        return $this->encodeStruct($struct, $fields, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function encodeStruct(Struct $struct, ResponseFields $fields, array $data, ?string $alias = null): array
    {
        $alias ??= $struct->getApiAlias();

        $vars = $struct->getVars();

        foreach ($data as $property => $value) {
            if ($property === 'customFields' && $value === []) {
                $data[$property] = $value = new \stdClass();
            } elseif ($property === 'extensions') {
                $data[$property] = $this->encodeExtensions($struct, $fields, $value);

                if ($data[$property] === []) {
                    unset($data[$property]);
                }

                continue;
            }

            if ($this->isProtected($alias, (string) $property)) {
                unset($data[$property]);

                continue;
            }

            if (!$fields->isAllowed($alias, (string) $property) && !$fields->hasNested($alias, (string) $property)) {
                unset($data[$property]);

                continue;
            }

            if (!\is_array($value)) {
                continue;
            }

            $object = $value;
            if (\array_key_exists($property, $vars)) {
                $object = $vars[$property];
            }

            if ($object instanceof Struct) {
                $data[$property] = $this->loop($object, $fields, $value);

                continue;
            }

            $data[$property] = $this->encodeNestedArray(
                $struct->getApiAlias(),
                (string) $property,
                $value,
                $fields,
                \is_array($object) ? $object : null,
                $this->getEntityName($struct)
            );
        }

        $data['apiAlias'] = $struct->getApiAlias();

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int|string, mixed>|null $objects
     * @param string|null $entityName entity whose field flags and custom field sets apply to the data, defaults to `$alias`
     *
     * @return array<string, mixed>
     */
    private function encodeNestedArray(string $alias, string $prefix, array $data, ResponseFields $fields, ?array $objects = null, ?string $entityName = null): array
    {
        $entityName ??= $alias;

        if ($prefix === 'customFields' && $data) {
            if ($this->blockedCustomFields === null) {
                $this->fetchBlockedCustomFields();
            }

            $blockedFields = $this->blockedCustomFields[$entityName] ?? [];
            $blockedFields = \array_merge($blockedFields, $this->blockedCustomFields['global'] ?? []);
            if ($blockedFields) {
                $blockedFieldsLookup = \array_flip($blockedFields);

                $data = \array_filter($data, static function ($key) use ($blockedFieldsLookup): bool {
                    return !isset($blockedFieldsLookup[$key]);
                }, \ARRAY_FILTER_USE_KEY);
            }
        }

        $hasNestedFields = $prefix === 'translated' || $fields->hasNested($alias, $prefix);

        foreach ($data as $property => &$value) {
            $object = $objects[$property] ?? null;
            if ($object instanceof Struct) {
                $value = $this->encodeStruct($object, $fields, $value);

                continue;
            }

            if (!$hasNestedFields) {
                continue;
            }

            if ($property === 'customFields' && $value === []) {
                $value = new \stdClass();
            }

            $accessor = $prefix . '.' . $property;
            if ($prefix === 'translated') {
                if ($this->isProtected($entityName, (string) $property)) {
                    unset($data[$property]);

                    continue;
                }

                $accessor = $property;
            }

            if (!$fields->isAllowed($alias, $accessor) && !$fields->hasNested($alias, $accessor)) {
                unset($data[$property]);

                continue;
            }

            if (!\is_array($value)) {
                continue;
            }

            $data[$property] = $this->encodeNestedArray($alias, $accessor, $value, $fields, \is_array($object) ? $object : null, $entityName);
        }

        unset($value);

        return $data;
    }

    /**
     * Breadcrumbs carry the translated values of their category, so the category definition applies to them
     */
    private function getEntityName(Struct $struct): string
    {
        if ($struct instanceof Breadcrumb) {
            return CategoryDefinition::ENTITY_NAME;
        }

        return $struct->getApiAlias();
    }

    private function isAllowed(string $type, string $property, ResponseFields $fields): bool
    {
        if ($this->isProtected($type, $property)) {
            return false;
        }

        return $fields->isAllowed($type, $property);
    }

    private function isProtected(string $type, string $property): bool
    {
        $key = $type . '.' . $property;
        if (isset($this->protections[$key])) {
            return $this->protections[$key];
        }

        if (!$this->registry->has($type)) {
            return $this->protections[$key] = false;
        }

        $definition = $this->registry->getByEntityName($type);

        $field = $definition->getField($property);

        if ($property === 'translated') {
            return $this->protections[$key] = false;
        }

        if (!$field) {
            return $this->protections[$key] = true;
        }

        $flag = $field->getFlag(ApiAware::class);

        if ($flag === null) {
            return $this->protections[$key] = true;
        }

        if (!$flag->isSourceAllowed(SalesChannelApiSource::class)) {
            return $this->protections[$key] = true;
        }

        return $this->protections[$key] = false;
    }

    /**
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    private function encodeExtensions(Struct $struct, ResponseFields $fields, array $value): array
    {
        $alias = $struct->getApiAlias();

        $extensions = array_keys($value);

        foreach ($extensions as $name) {
            if ($name === 'search') {
                if (!$fields->isAllowed($alias, $name)) {
                    unset($value[$name]);

                    continue;
                }

                $value[$name] = $this->encodeNestedArray($alias, 'search', $value[$name], $fields);

                continue;
            }
            if ($name === 'foreignKeys') {
                // loop the foreign keys array with the api alias of the original struct to scope the values within the same entity definition
                $extension = $struct->getExtension('foreignKeys');

                if (!$extension instanceof Struct) {
                    unset($value[$name]);

                    continue;
                }

                $value[$name] = $this->encodeStruct($extension, $fields, $value['foreignKeys'], $alias);

                // only api alias inside, remove it
                if (\count($value[$name]) === 1) {
                    unset($value[$name]);
                }

                continue;
            }

            if (!$this->isAllowed($alias, $name, $fields)) {
                unset($value[$name]);

                continue;
            }

            $extension = $struct->getExtension($name);
            if ($extension === null) {
                continue;
            }

            $value[$name] = $this->loop($extension, $fields, $value[$name]);
        }

        return $value;
    }

    private function fetchBlockedCustomFields(): void
    {
        /** @var list<array<string, string>> */
        $blockedCustomFields = $this->connection->fetchAllAssociative(
            '# struct-encoder::fetch-blocked-custom-fields
            SELECT
                COALESCE(cfsr.entity_name, "global") as entity_name,
                cf.name
            FROM custom_field cf
            LEFT JOIN custom_field_set_relation cfsr ON cfsr.set_id = cf.set_id
            WHERE cf.store_api_aware = 0
        '
        );

        $this->blockedCustomFields = [];

        foreach ($blockedCustomFields as $blockedCustomField) {
            $this->blockedCustomFields[$blockedCustomField['entity_name']][] = $blockedCustomField['name'];
        }
    }
}
