<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Log\Package;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ArrowFunctionExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Expression\Ternary\ConditionalTernary;
use Twig\Node\Expression\Variable\AssignContextVariable;
use Twig\Node\Expression\Variable\ContextVariable;
use Twig\Node\ForNode;
use Twig\Node\Node;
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
    private function getVariables(iterable $nodes, array $aliases = [], ?Node $skip = null): array
    {
        $variables = [];
        foreach ($nodes as $node) {
            if ($node === $skip || $node instanceof AssignContextVariable || $node instanceof ArrowFunctionExpression) {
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

            if ($node instanceof ConstantExpression && $nodes instanceof GetAttrExpression) {
                $value = $node->getAttribute('value');
                if (\is_string($value) && $value !== '') {
                    $variables[$value] = $value;
                }

                continue;
            }

            if ($node instanceof GetAttrExpression) {
                $target = $node->getNode('node');
                $reads = $this->getVariables([$target], $aliases);
                // The attribute and its arguments. The accessed expression is already resolved.
                $attribute = $this->getVariables($node, $aliases, $target);

                if (\count($reads) !== 1) {
                    // The accessed expression can have several values, for example a ternary or a fallback.
                    // Each value gets the attribute on its own, the values must not be glued into one path.
                    $attribute = array_diff_key($attribute, $reads);
                    $values = $target instanceof ConditionalTernary ? $this->getAliasPaths([$target], $aliases) : $reads;

                    foreach ($values as $value) {
                        // A value without a path, for example a variable that holds null, has nothing to append to.
                        if ($value !== '') {
                            $path = implode('.', [$value => $value] + $attribute);
                            $variables[$path] = $path;
                        }
                    }

                    // The condition of a ternary is only read, and so is the attribute if there is no value to append it to.
                    $variables += array_diff_key($reads, $values) + ($values === [] ? $attribute : []);

                    continue;
                }

                $path = implode('.', $reads + $attribute);
                if ($path !== '') {
                    $variables[$path] = $path;
                }

                continue;
            }

            if ($node instanceof ForNode) {
                $source = $node->getNode('value_target')->getAttribute('name');

                // The sequence can be an expression (e.g. filtered or conditional) over a variable with several paths.
                $targets = $this->getVariables([$node->getNode('seq')], $aliases);

                $aliases[$source] = \count($targets) <= 1 ? (string) (reset($targets) ?: '') : array_values($targets);
            }

            if ($node instanceof SetNode) {
                $names = $node->getNode('names');
                $values = $node->getNode('values');

                $valuePaths = [];
                foreach ($names as $index => $nameNode) {
                    // `{% set a, b = x, y %}` assigns the values by position.
                    $value = \count($names) > 1 ? [$values->getNode((string) $index)] : $values;
                    $valuePaths[$nameNode->getAttribute('name')] = $this->getAliasPaths($value, $aliases);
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
            }

            if ($node instanceof Node) {
                $variables += $this->getVariables($node, $aliases);
            }
        }

        return $variables;
    }

    /**
     * @param iterable<Node> $values
     * @param array<mixed> $aliases
     *
     * @return array<mixed>
     */
    private function getAliasPaths(iterable $values, array $aliases): array
    {
        $paths = [];
        foreach ($values as $value) {
            if ($value instanceof ConditionalTernary) {
                // The condition is a dependency, but only the branches can become the alias value.
                $paths += $this->getAliasPaths([$value->getNode('left'), $value->getNode('right')], $aliases);

                continue;
            }

            $paths += $this->getVariables([$value], $aliases);
        }

        return $paths;
    }
}
