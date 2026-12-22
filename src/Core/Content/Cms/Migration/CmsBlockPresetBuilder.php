<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\ResolvedByLoaderBranch;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\LayoutPresetNameResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\Log\Package;
use Twig\Environment;
use Twig\Error\Error as TwigError;

use function Symfony\Component\String\u;

/**
 * Rebuilds an old block from the layout preset named `cms-block-<block type>`, such as `Sw:CmsBlockImageTextRow`
 * from `cms-block-image-text-row.yaml` for `image-text-row`. A plugin or app that shipped a block ships its preset under
 * its own prefix, such as `AcmeTheme:CmsBlockAcmeTeaser` for `acme-teaser`. A core preset of the name wins. Otherwise,
 * as the database does not record who shipped a block, the extensions with the block's storefront template
 * `storefront/block/cms-block-<type>.html.twig` are asked in the order of the namespace hierarchy, and the first that
 * ships a preset of the name provides it. A block of the Admin Extension SDK is rendered through the storefront's app
 * renderer template, which shows the Twig block `block_app_renderer_<app block name>` that the extension's override of
 * that template defines; the first extension whose override defines it ships the block, and no core preset applies.
 * Without such an override, the block has the storefront's default layout, and so it gets no preset.
 * Each migrated element, in reading order, replaces the first preset element of its component no element replaced
 * yet, at any depth, such as the buy box of `cms-block-gallery-buybox`. When an element finds no such place, the block
 * gets no preset rather than a half-filled one.
 * A preset element no migrated element replaces keeps its filler content.
 *
 * @internal
 */
#[Package('discovery')]
class CmsBlockPresetBuilder
{
    private const BLOCK_TEMPLATE = 'storefront/block/cms-block-%s.html.twig';

    /**
     * Presets that rebuild an old block are named `cms-block-<block type>`, like the block's storefront template, so a
     * block never picks up a preset made for something else, such as `image-slider.yaml` for the block `image-slider`.
     */
    private const PRESET_FILE_PREFIX = 'cms-block-';

    /**
     * Blocks whose layout an existing preset already covers, so no preset repeats another.
     */
    private const PRESET_ALIASES = [
        'image-text-bubble' => 'Sw:CmsBlockImageTextRow',
    ];

    public function __construct(
        private readonly AbstractContentSystemLayoutPresetRegistry $presets,
        private readonly LayoutPresetNameResolver $presetNames,
        private readonly Environment $twig,
        private readonly CurrentNamespaceHierarchy $namespaceHierarchy,
        private readonly AbstractContentSystemBindingSpecificationRegistry $bindings,
    ) {
    }

    /**
     * @param list<CmsMigrationNode> $cells one node per migrated element, in the reading order of the old slots
     * @param bool $isAppBlock whether the block is one of the Admin Extension SDK, named by its app block name
     *
     * @return list<CmsMigrationNode>|null the preset's elements with the slots filled in, null when no preset matches the
     *                                     block or the preset has no place for every element
     */
    public function build(string $blockType, array $cells, bool $isAppBlock = false): ?array
    {
        $presetId = $this->presetId($blockType, $isAppBlock);
        if ($presetId === null) {
            return null;
        }

        $layout = array_map(CmsMigrationNode::fromPreset(...), $this->presets->get($presetId)->payload);
        $taken = [];
        foreach ($cells as $cell) {
            $target = $this->findMatch($layout, $taken, $cell);
            if ($target === null) {
                return null;
            }

            $replacement = $this->merge($target, $cell);
            $taken[] = $replacement->id;
            $layout = $this->replace($layout, $target->id, $replacement);
        }

        return $layout;
    }

    private function presetId(string $blockType, bool $isAppBlock): ?string
    {
        // A preset name is dashed, so a block type like `AcmeTeaser` or `acme_teaser` looks for `cms-block-acme-teaser`.
        $presetFile = self::PRESET_FILE_PREFIX . u($blockType)->kebab() . '.yaml';

        try {
            if ($isAppBlock) {
                $origin = $this->appBlockOrigin($blockType);
                $presetId = $origin === null ? null : $this->presetNames->resolve($presetFile, $origin);

                return $presetId !== null && $this->presets->has($presetId) ? $presetId : null;
            }

            $coreId = $this->presetNames->resolve($presetFile, 'Sw');
            if (isset(self::PRESET_ALIASES[$blockType])) {
                return self::PRESET_ALIASES[$blockType];
            }

            if ($this->presets->has($coreId)) {
                return $coreId;
            }

            // A theme that restyles a plugin's block without a preset of its own leaves the plugin's preset in place.
            foreach ($this->templateOrigins($blockType) as $origin) {
                $presetId = $this->presetNames->resolve($presetFile, $origin);
                if ($this->presets->has($presetId)) {
                    return $presetId;
                }
            }
        } catch (ContentSystemException) {
            return null;
        }

        return null;
    }

    /**
     * The first extension whose override of the app renderer template defines the Twig block the storefront renders
     * for the Admin Extension SDK block, null when none does. The override is parsed, not rendered.
     */
    private function appBlockOrigin(string $appBlockName): ?string
    {
        $twigBlock = 'block_app_renderer_' . str_replace('-', '_', $appBlockName);
        foreach ($this->templateOrigins(CmsLayoutStructureConverter::APP_RENDERER_BLOCK) as $origin) {
            $template = '@' . $origin . '/' . \sprintf(self::BLOCK_TEMPLATE, CmsLayoutStructureConverter::APP_RENDERER_BLOCK);
            try {
                $module = $this->twig->parse($this->twig->tokenize($this->twig->getLoader()->getSourceContext($template)));
            } catch (TwigError) {
                continue;
            }

            if ($module->getNode('blocks')->hasNode($twigBlock)) {
                return $origin;
            }
        }

        return null;
    }

    /**
     * The plugins and apps with the block's storefront template, in the order of the namespace hierarchy; the
     * storefront's own templates belong to the core blocks. An Admin API request knows no sales channel, so its
     * hierarchy lists every active theme in plugin order rather than by a sales channel's theme inheritance.
     *
     * @return list<string>
     */
    private function templateOrigins(string $blockType): array
    {
        $template = \sprintf(self::BLOCK_TEMPLATE, $blockType);
        $origins = [];
        foreach (array_keys($this->namespaceHierarchy->get()) as $namespace) {
            if ($namespace !== 'Storefront' && $this->twig->getLoader()->exists('@' . $namespace . '/' . $template)) {
                $origins[] = (string) $namespace;
            }
        }

        return $origins;
    }

    /**
     * The first preset element in reading order, at any depth, of the cell's component that is neither taken nor
     * holds a taken element.
     *
     * @param list<CmsMigrationNode> $nodes
     * @param list<string> $taken the ids of the preset elements a slot replaced
     */
    private function findMatch(array $nodes, array $taken, CmsMigrationNode $cell): ?CmsMigrationNode
    {
        foreach ($nodes as $node) {
            if (\in_array($node->id, $taken, true)) {
                continue;
            }

            if ($this->fits($cell, $node) && !$this->holdsTaken($node->children(), $taken)) {
                return $node;
            }

            $found = $this->findMatch($node->children(), $taken, $cell);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * A cell fits a preset element of its component. A cell with slots, such as a container, only fits one whose
     * children have the same components, so it never takes the place of the preset's frame or of a column it does
     * not resemble.
     */
    private function fits(CmsMigrationNode $cell, CmsMigrationNode $node): bool
    {
        if ($node->component !== $cell->component) {
            return false;
        }

        $components = static fn (CmsMigrationNode $parent): array => array_map(static fn (CmsMigrationNode $child): string => $child->component, $parent->children());

        return $cell->slots === [] || $components($cell) === $components($node);
    }

    /**
     * @param list<CmsMigrationNode> $nodes
     * @param list<string> $taken the ids of the preset elements a slot replaced
     */
    private function holdsTaken(array $nodes, array $taken): bool
    {
        foreach ($nodes as $node) {
            if (\in_array($node->id, $taken, true) || $this->holdsTaken($node->children(), $taken)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The migrated element with the preset element's settings it does not set itself, such as a frame or filler. A
     * preset mapping of a property the old element set a value for is dropped, so it cannot replace that value, such
     * as a gallery's own images.
     */
    private function merge(CmsMigrationNode $preset, CmsMigrationNode $migrated): CmsMigrationNode
    {
        $withValue = $this->propertiesWithValue($migrated);
        $presetMappings = array_filter(
            $preset->acceptsContext,
            static fn (string $property): bool => !\in_array($property, $withValue, true),
            \ARRAY_FILTER_USE_KEY,
        );

        return $migrated->with(
            properties: [...$preset->properties, ...$migrated->properties],
            slots: $migrated->slots === [] ? $preset->slots : $migrated->slots,
            style: [...$preset->style, ...$migrated->style],
            acceptsContext: [...$presetMappings, ...$migrated->acceptsContext],
        );
    }

    /**
     * The properties the element holds a value for; a reference property also through the key its default binding
     * stores the value under, such as `mediaIds` for the gallery's `mediaItems`.
     *
     * @return list<string>
     */
    private function propertiesWithValue(CmsMigrationNode $node): array
    {
        $properties = array_keys($node->properties);
        foreach ($this->bindings->byType($node->component) as $specification) {
            if (!$specification->isDefault()) {
                continue;
            }

            foreach ($specification->resolves() as $property => $binding) {
                $storedKey = $binding->config[ResolvedByLoaderBranch::STORAGE_KEY_CONFIG_KEY] ?? null;
                if (\is_string($storedKey) && \in_array($storedKey, $properties, true)) {
                    $properties[] = $property;
                }
            }
        }

        return $properties;
    }

    /**
     * @param list<CmsMigrationNode> $nodes
     *
     * @return list<CmsMigrationNode>
     */
    private function replace(array $nodes, string $id, CmsMigrationNode $replacement): array
    {
        return array_map(
            fn (CmsMigrationNode $node): CmsMigrationNode => $node->id === $id
                ? $replacement
                : $node->with(slots: array_map(fn (array $children): array => $this->replace($children, $id, $replacement), $node->slots)),
            $nodes,
        );
    }
}
