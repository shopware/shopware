<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Framework\Log\Package;

/**
 * Checks a migration mapping completely before it is used, wherever it was loaded from, so a typo fails loudly
 * with its origin and position instead of silently dropping a value. The format is documented in README.md.
 *
 * @internal
 */
#[Package('discovery')]
class CmsMigrationMappingValidator
{
    /**
     * Fields of the old block that a `block` expression can read.
     */
    private const BLOCK_FIELDS = ['sectionPosition'];

    /**
     * A mapping is checked completely before it is used, so a typo fails loudly with its file and position instead
     * of silently dropping a value.
     *
     * @return array<string, mixed>
     */
    public function validate(mixed $mapping, string $file): array
    {
        if (!\is_array($mapping)) {
            throw CmsException::migrationInvalidMapping($file, '', 'the file must contain a map');
        }

        $this->assertKeys($mapping, ['layout'], $file, '');
        if (!\is_array($mapping['layout'] ?? null)) {
            throw CmsException::migrationInvalidMapping($file, 'layout', 'a mapping declares a list of nodes, which may be empty');
        }

        $this->assertNodes($mapping['layout'], $file, 'layout');

        return $mapping;
    }

    private function assertNodes(mixed $nodes, string $file, string $path): void
    {
        if (!\is_array($nodes) || !array_is_list($nodes)) {
            throw CmsException::migrationInvalidMapping($file, $path, 'must be a list of nodes');
        }

        foreach ($nodes as $index => $node) {
            $nodePath = $path . '.' . $index;
            if (!\is_array($node)) {
                throw CmsException::migrationInvalidMapping($file, $nodePath, 'a node must be a map');
            }

            if (isset($node['preset'])) {
                $this->assertKeys($node, ['preset'], $file, $nodePath);
                if (!\is_string($node['preset'])) {
                    throw CmsException::migrationInvalidMapping($file, $nodePath, 'a "preset" node names a layout preset, like "Sw:BuyBox"');
                }

                continue;
            }

            $this->assertKeys($node, ['component', 'properties', 'slots', 'style', 'acceptsContext'], $file, $nodePath);
            if (!\is_string($node['component'] ?? null)) {
                throw CmsException::migrationInvalidMapping($file, $nodePath, 'a node needs a "component" or a "preset"');
            }

            foreach ($node['properties'] ?? [] as $key => $value) {
                if (\is_array($value) && \array_key_exists('block', $value)) {
                    $this->assertBlockExpression($value, $file, $nodePath . '.properties.' . $key);
                } elseif (\is_array($value) && \array_key_exists('config', $value)) {
                    $this->assertExpression($value, $file, $nodePath . '.properties.' . $key);
                }
            }

            foreach ($node['slots'] ?? [] as $name => $children) {
                $this->assertNodes($children, $file, $nodePath . '.slots.' . $name);
            }
        }
    }

    /**
     * @param array<string, mixed> $expression
     */
    private function assertExpression(array $expression, string $file, string $path): void
    {
        $this->assertKeys($expression, ['config', 'map', 'default', 'mapTo', 'mappedFormat'], $file, $path);

        if (!\is_string($expression['config']) || \in_array('', explode('.', $expression['config']), true)) {
            throw CmsException::migrationInvalidMapping($file, $path . '.config', 'must name a config key of the old element, optionally followed by a path like "sliderItems.*.mediaId"');
        }

        foreach (['mapTo', 'mappedFormat'] as $key) {
            if (isset($expression[$key]) && !\is_string($expression[$key])) {
                throw CmsException::migrationInvalidMapping($file, $path . '.' . $key, 'must be a string');
            }
        }

        if (isset($expression['map']) && !\is_array($expression['map'])) {
            throw CmsException::migrationInvalidMapping($file, $path . '.map', 'must map old values to new values');
        }

        if (isset($expression['mappedFormat']) && substr_count($expression['mappedFormat'], '%s') !== 1) {
            throw CmsException::migrationInvalidMapping($file, $path . '.mappedFormat', 'must contain "%s" exactly once');
        }
    }

    /**
     * @param array<string, mixed> $expression
     */
    private function assertBlockExpression(array $expression, string $file, string $path): void
    {
        $this->assertKeys($expression, ['block', 'map', 'default'], $file, $path);

        if (!\in_array($expression['block'], self::BLOCK_FIELDS, true)) {
            throw CmsException::migrationInvalidMapping($file, $path . '.block', \sprintf('must name a field of the old block, allowed are: %s', implode(', ', self::BLOCK_FIELDS)));
        }

        if (isset($expression['map']) && !\is_array($expression['map'])) {
            throw CmsException::migrationInvalidMapping($file, $path . '.map', 'must map old values to new values');
        }
    }

    /**
     * @param array<array-key, mixed> $map
     * @param list<string> $allowed
     */
    private function assertKeys(array $map, array $allowed, string $file, string $path): void
    {
        $unknown = array_diff(array_map('strval', array_keys($map)), $allowed);
        if ($unknown !== []) {
            throw CmsException::migrationInvalidMapping($file, $path, \sprintf('unknown key "%s", allowed are: %s', reset($unknown), implode(', ', $allowed)));
        }
    }
}
