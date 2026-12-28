<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\ApiDefinition\Generator;

use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Finder\Finder;

/**
 * @internal
 *
 * @phpstan-import-type OpenApiSpec from DefinitionService
 */
#[Package('framework')]
class OpenApiFileLoader
{
    private const NULL_SCHEMA = ['type' => 'null'];

    /**
     * @param string[] $paths
     */
    public function __construct(private readonly array $paths)
    {
    }

    /**
     * @return OpenApiSpec
     */
    public function loadOpenapiSpecification(): array
    {
        $spec = [
            'paths' => [],
            'components' => [],
            'tags' => [],
        ];

        if (empty($this->paths)) {
            return $spec;
        }

        $finder = new Finder();
        $finder->in($this->paths)->name('*.json');

        foreach ($finder as $entry) {
            try {
                $data = json_decode((string) file_get_contents($entry->getPathname()), true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw ApiException::invalidSchemaDefinitions($entry->getPathname(), $exception);
            }

            $data = $this->convertNullableKeywords($data);

            $spec['paths'] = \array_replace_recursive($spec['paths'], $data['paths'] ?? []);
            $spec['components'] = array_merge_recursive(
                $spec['components'],
                $data['components'] ?? []
            );
            $spec['tags'] = array_merge_recursive(
                $spec['tags'],
                $data['tags'] ?? []
            );
        }

        return $spec;
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    private function convertNullableKeywords(array $node): array
    {
        foreach ($node as $key => $value) {
            if (\is_array($value)) {
                $node[$key] = $this->convertNullableKeywords($value);
            }
        }

        $schemaKeywords = array_intersect_key($node, array_flip(['type', 'enum', '$ref', 'allOf', 'oneOf', 'anyOf']));
        if (!\is_bool($node['nullable'] ?? null) || $schemaKeywords === []) {
            return $node;
        }

        $nullable = $node['nullable'];
        unset($node['nullable']);

        return $nullable ? $this->allowNull($node) : $node;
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

        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (\is_array($schema[$keyword] ?? null) && !\in_array(self::NULL_SCHEMA, $schema[$keyword], true)) {
                $schema[$keyword][] = self::NULL_SCHEMA;
            }
        }

        $branch = array_intersect_key($schema, array_flip(['$ref', 'allOf']));
        if ($branch !== [] && !isset($schema['oneOf'])) {
            $schema = array_diff_key($schema, $branch);
            $schema['oneOf'] = [$branch, self::NULL_SCHEMA];
        }

        return $schema;
    }
}
