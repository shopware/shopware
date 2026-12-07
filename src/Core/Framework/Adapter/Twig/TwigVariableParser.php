<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Log\Package;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ArrowFunctionExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Expression\OperatorEscapeInterface;
use Twig\Node\Expression\Variable\AssignContextVariable;
use Twig\Node\Expression\Variable\ContextVariable;
use Twig\Node\ForNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Node\SetNode;

#[Package('framework')]
#[BecomesInternal(version: 'v6.8.0')]
class TwigVariableParser
{
    /**
     * @internal
     */
    public function __construct(private readonly Environment $twig)
    {
    }

    /**
     * @return array<mixed>
     */
    public function parse(string $template): array
    {
        $loader = new ArrayLoader(['content.html.twig' => $template]);

        $source = $loader->getSourceContext('content.html.twig');

        $stream = $this->twig->tokenize($source);

        $parsed = $this->twig->parse($stream);

        return array_values($this->getVariables($parsed));
    }

    /**
     * @param array<Node> $nodes
     * @param array<mixed> $aliases
     *
     * @return array<mixed>
     */
    private function getVariables(iterable $nodes, array $aliases = []): array
    {
        $variables = [];
        foreach ($nodes as $node) {
            if ($node instanceof AssignContextVariable || $node instanceof ArrowFunctionExpression) {
                continue;
            }

            if ($node instanceof ContextVariable) {
                $name = $node->getAttribute('name');

                if (isset($aliases[$name]) && \is_array($aliases[$name])) {
                    foreach ($aliases[$name] as $path) {
                        $variables[$path] = $path;
                    }

                    continue;
                }

                if (isset($aliases[$name])) {
                    $name = $aliases[$name];
                }

                $variables[$name] = $name;

                continue;
            }

            if ($node instanceof GetAttrExpression) {
                $target = $node->getNode('node');
                $targetPaths = $this->getValuePaths($target, $aliases);

                $variables += $this->appendAttribute($targetPaths, $node, $aliases);

                if ($targetPaths === []) {
                    // A target without a path, for example a literal, has nothing to append to.
                    $variables += $this->getAttributeReads($node, $aliases);
                }

                // Reads of the target that are not covered by a longer path, for example the condition of a ternary.
                $variables += array_diff_key($this->getVariables([$target], $aliases), $targetPaths);

                continue;
            }

            if ($node instanceof ForNode) {
                $source = $node->getNode('value_target')->getAttribute('name');

                // The sequence can be an expression (e.g. filtered or conditional) over a variable with several paths.
                $targets = $this->getValuePaths($node->getNode('seq'), $aliases);

                $aliases[$source] = \count($targets) <= 1 ? (string) (reset($targets) ?: '') : array_values($targets);
            }

            if ($node instanceof SetNode) {
                $names = $node->getNode('names');
                $values = $node->getNode('values');

                // `{% set a, b = x, y %}` reads all values before it assigns them by position.
                $variables += $this->getVariables([$values], $aliases);

                $valuePaths = [];
                foreach ($names as $index => $nameNode) {
                    // A captured block is a single value.
                    $value = $values instanceof Nodes ? $values->getNode((string) $index) : $values;
                    $valuePaths[$nameNode->getAttribute('name')] = $this->getValuePaths($value, $aliases);
                }

                foreach ($valuePaths as $varName => $resolvedValues) {
                    // Several paths (e.g. a conditional expression or a fallback) must not be glued together into
                    // one bogus association: keep each path, later accesses are resolved against every one of them.
                    if (\count($resolvedValues) <= 1) {
                        $aliases[$varName] = (string) (reset($resolvedValues) ?: '');
                    } else {
                        $aliases[$varName] = array_values($resolvedValues);
                    }
                }

                continue;
            }

            if ($node instanceof Node) {
                $variables += $this->getVariables($node, $aliases);
            }
        }

        return $variables;
    }

    /**
     * Returns the paths that the value of an expression can come from.
     *
     * @param array<mixed> $aliases
     *
     * @return array<mixed>
     */
    private function getValuePaths(Node $node, array $aliases): array
    {
        if ($node instanceof GetAttrExpression) {
            return $this->appendAttribute($this->getValuePaths($node->getNode('node'), $aliases), $node, $aliases);
        }

        if ($node instanceof FilterExpression) {
            // Filters like first, last, slice or sort return elements of their input.
            $paths = $this->getValuePaths($node->getNode('node'), $aliases);

            if (\in_array($node->getAttribute('name'), ['batch', 'default', 'merge', 'reduce'], true)) {
                // The result of these filters can also come from their arguments.
                foreach ($node->getNode('arguments') as $argument) {
                    $paths += $this->getValuePaths($argument, $aliases);
                }
            }

            return $paths;
        }

        if ($node instanceof OperatorEscapeInterface) {
            // Only these operands can become the value, the condition of a ternary for example is only read.
            $paths = [];
            foreach ($node->getOperandNamesToEscape() as $operand) {
                $paths += $this->getValuePaths($node->getNode($operand), $aliases);
            }

            return $paths;
        }

        return $this->getVariables([$node], $aliases);
    }

    /**
     * @param array<mixed> $paths
     * @param array<mixed> $aliases
     *
     * @return array<mixed>
     */
    private function appendAttribute(array $paths, GetAttrExpression $node, array $aliases): array
    {
        $attribute = $node->getNode('attribute');
        $name = $attribute instanceof ConstantExpression ? $attribute->getAttribute('value') : null;

        // An index such as `items[0]` keeps the path of the target.
        // A dynamic attribute and the arguments of a method call are appended as they are read.
        $suffix = \is_string($name) && $name !== '' ? [$name => $name] : [];
        $suffix += $this->getAttributeReads($node, $aliases);

        if (\count($paths) > 1) {
            // A value without a path, for example a variable that holds null, adds no path next to the others.
            unset($paths['']);
        }

        $result = [];
        foreach ($paths as $path) {
            $appended = implode('.', [$path => $path] + $suffix);
            if ($appended !== '') {
                $result[$appended] = $appended;
            }
        }

        return $result;
    }

    /**
     * Returns the reads of a dynamic attribute and of the arguments of a method call.
     *
     * @param array<mixed> $aliases
     *
     * @return array<mixed>
     */
    private function getAttributeReads(GetAttrExpression $node, array $aliases): array
    {
        $attribute = $node->getNode('attribute');
        $reads = $attribute instanceof ConstantExpression ? [] : $this->getVariables([$attribute], $aliases);

        if ($node->hasNode('arguments')) {
            $reads += $this->getVariables([$node->getNode('arguments')], $aliases);
        }

        return $reads;
    }
}
