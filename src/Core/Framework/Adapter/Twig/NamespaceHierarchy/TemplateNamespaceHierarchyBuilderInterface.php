<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy;

use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
interface TemplateNamespaceHierarchyBuilderInterface
{
    /**
     * Builds or modifies the template namespace hierarchy for Twig template resolution.
     *
     * This interface is part of a chain-of-responsibility pattern where multiple builders
     * can sequentially modify the hierarchy. Each builder receives the current state and
     * can add, remove, or reorder namespaces.
     *
     * BundleHierarchyBuilder initially sorts namespaces by ascending integer priority.
     * With an active storefront theme, theme inheritance determines the final order:
     * extensions in the @Plugins group use descending priority, while explicit view
     * inheritance positions determine the placement of individually listed namespaces.
     *
     * TemplateFinder consumes the final array order, not the priority values.
     * It returns the first matching template, skipping the originally requested template
     * until fallback. When resolving a template's parent, lookup starts after its source
     * namespace and wraps around to the beginning of the hierarchy.
     *
     * @param array<string, int> $namespaceHierarchy Current hierarchy state from previous builders
     *
     * @return array<string, int> Modified hierarchy to pass to the next builder
     */
    public function buildNamespaceHierarchy(array $namespaceHierarchy): array;
}
