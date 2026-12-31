<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\ApiDefinition\Generator;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class OpenApiNullableConverter
{
    private const NULL_SCHEMA = ['type' => 'null'];

    private const DOCUMENT_DATA_KEYWORDS = ['example', 'examples'];

    private const SUBSCHEMA_KEYWORDS = [
        'items',
        'additionalProperties',
        'not',
        'contains',
        'propertyNames',
        'if',
        'then',
        'else',
        'unevaluatedItems',
        'unevaluatedProperties',
        'contentSchema',
    ];

    private const SUBSCHEMA_COLLECTION_KEYWORDS = [
        'properties',
        'patternProperties',
        'dependentSchemas',
        '$defs',
        'definitions',
        'allOf',
        'oneOf',
        'anyOf',
        'prefixItems',
    ];

    private const COMPOSITION_KEYWORDS = ['$ref', 'allOf', 'oneOf', 'anyOf'];

    /**
     * @param array<array-key, mixed> $document
     *
     * @return array<array-key, mixed>
     */
    public function convertDocument(array $document, ?string $parentKey = null): array
    {
        foreach ($document as $key => $value) {
            if (!\is_array($value) || \in_array($key, self::DOCUMENT_DATA_KEYWORDS, true)) {
                continue;
            }

            if ($key === 'schema') {
                $document[$key] = $this->convertSchema($value);
            } elseif ($key === 'schemas' && $parentKey === 'components') {
                $document[$key] = $this->convertSchemas($value);
            } else {
                $document[$key] = $this->convertDocument($value, (string) $key);
            }
        }

        return $document;
    }

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    public function convertSchema(array $schema): array
    {
        foreach ($schema as $key => $value) {
            if (!\is_array($value)) {
                continue;
            }

            if (\in_array($key, self::SUBSCHEMA_KEYWORDS, true)) {
                $schema[$key] = $this->convertSchema($value);
            } elseif (\in_array($key, self::SUBSCHEMA_COLLECTION_KEYWORDS, true)) {
                $schema[$key] = $this->convertSchemas($value);
            }
        }

        if (!\is_bool($schema['nullable'] ?? null)) {
            return $schema;
        }

        $nullable = $schema['nullable'];
        unset($schema['nullable']);

        return $nullable ? $this->allowNull($schema) : $schema;
    }

    /**
     * @param array<array-key, mixed> $schemas
     *
     * @return array<array-key, mixed>
     */
    private function convertSchemas(array $schemas): array
    {
        foreach ($schemas as $key => $schema) {
            if (\is_array($schema)) {
                $schemas[$key] = $this->convertSchema($schema);
            }
        }

        return $schemas;
    }

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    private function allowNull(array $schema): array
    {
        if (isset($schema['type'])) {
            $schema['type'] = array_values(array_unique([...(array) $schema['type'], 'null']));
        }

        if (\is_array($schema['enum'] ?? null) && !\in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        $composition = array_intersect_key($schema, array_flip(self::COMPOSITION_KEYWORDS));
        if ($composition === []) {
            return $schema;
        }

        if (array_keys($composition) === ['anyOf'] && \is_array($schema['anyOf'])) {
            if (!\in_array(self::NULL_SCHEMA, $schema['anyOf'], true)) {
                $schema['anyOf'][] = self::NULL_SCHEMA;
            }

            return $schema;
        }

        $schema = array_diff_key($schema, $composition);
        $schema['anyOf'] = [$composition, self::NULL_SCHEMA];

        return $schema;
    }
}
