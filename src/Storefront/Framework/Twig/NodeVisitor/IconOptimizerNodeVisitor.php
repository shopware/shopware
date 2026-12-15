<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Twig\NodeVisitor;

use Shopware\Core\Framework\Adapter\Twig\TemplateFinderInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\Twig\Extension\IconCacheTwigFilter;
use Shopware\Storefront\Framework\Twig\Node\StaticIconNode;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\Unary\SpreadUnary;
use Twig\Node\IncludeNode;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Runtime\EscaperRuntime;

/**
 * @internal
 */
#[Package('discovery')]
final class IconOptimizerNodeVisitor implements NodeVisitorInterface
{
    private const ICON_TEMPLATE = '@Storefront/storefront/utilities/icon.html.twig';

    private const ALLOWED_KEYS = [
        'name' => true,
        'pack' => true,
        'namespace' => true,
        'size' => true,
        'color' => true,
        'rotation' => true,
        'flip' => true,
        'class' => true,
        'ariaHidden' => true,
        'ariaLabel' => true,
    ];

    public function __construct(
        private readonly TemplateFinderInterface $templateFinder,
    ) {
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof IncludeNode) {
            return $this->optimizeIconInclude($node, $env);
        }

        if ($node instanceof FunctionExpression && $node->getAttribute('name') === 'source') {
            return $this->optimizeStaticSvgSource($node, $env);
        }

        return $node;
    }

    public function getPriority(): int
    {
        return 10;
    }

    private function optimizeIconInclude(IncludeNode $node, Environment $env): Node
    {
        if ($node->getAttribute('ignore_missing')) {
            return $node;
        }

        $expr = $node->getNode('expr');
        if (!$expr instanceof ConstantExpression || $expr->getAttribute('value') !== self::ICON_TEMPLATE) {
            return $node;
        }

        if (!$node->hasNode('variables')) {
            return $node;
        }

        $variables = $node->getNode('variables');
        if (!$variables instanceof ArrayExpression) {
            return $node;
        }

        $passedVariables = $this->extractAllowedVariables($variables);
        if ($passedVariables === null) {
            return $node;
        }

        $name = $this->extractConstantString($passedVariables, 'name');
        if ($name === null) {
            return $node;
        }

        $packExplicit = \array_key_exists('pack', $passedVariables);
        if ($packExplicit) {
            $pack = $this->extractConstantString($passedVariables, 'pack');
            if ($pack === null) {
                return $node;
            }
        } else {
            $pack = 'default';
        }

        $namespaceExplicit = \array_key_exists('namespace', $passedVariables);
        if ($namespaceExplicit) {
            $namespace = $this->extractConstantString($passedVariables, 'namespace');
            if ($namespace === null) {
                return $node;
            }
        } else {
            $namespace = 'Storefront';
        }

        try {
            $resolvedTemplate = $this->templateFinder->find(self::ICON_TEMPLATE);
        } catch (LoaderError) {
            return $node;
        }

        if ($resolvedTemplate !== self::ICON_TEMPLATE) {
            return $node;
        }

        $iconPath = \sprintf('@%s/assets/icon/%s/%s.svg', $namespace, $pack, $name);

        try {
            $svg = $env->getLoader()->getSourceContext($iconPath)->getCode();
        } catch (LoaderError) {
            return $node;
        }

        $escaper = $env->getRuntime(EscaperRuntime::class);
        $charset = $env->getCharset();
        $escapedName = (string) $escaper->escape($name, 'html', $charset, true);

        $staticStyles = [];
        foreach (StaticIconNode::STYLE_KEYS as $styleKey) {
            if (!\array_key_exists($styleKey, $passedVariables)) {
                continue;
            }

            $styleExpr = $passedVariables[$styleKey];
            if (!$styleExpr instanceof ConstantExpression) {
                continue;
            }

            $value = $styleExpr->getAttribute('value');
            if (!\is_scalar($value) && $value !== null) {
                continue;
            }

            if ($value === null || $value === false || $value === '') {
                $staticStyles[$styleKey] = '';

                continue;
            }

            $staticStyles[$styleKey] = (string) $escaper->escape((string) $value, 'html', $charset, true);
        }

        $cacheEntry = IconCacheTwigFilter::extractCacheEntry($svg);
        $only = (bool) $node->getAttribute('only');
        $line = $node->getTemplateLine();

        $fallback = $only
            ? null
            : new IncludeNode(
                new ConstantExpression(self::ICON_TEMPLATE, $line),
                $variables,
                false,
                false,
                $line,
            );

        return new StaticIconNode(
            escapedName: $escapedName,
            pack: $pack,
            packExplicit: $packExplicit,
            namespaceExplicit: $namespaceExplicit,
            only: $only,
            svg: $svg,
            iconId: $cacheEntry['id'] ?? null,
            strippedSvg: $cacheEntry['stripped'] ?? $svg,
            staticStyles: $staticStyles,
            variables: $variables,
            fallback: $fallback,
            lineno: $line,
        );
    }

    private function optimizeStaticSvgSource(FunctionExpression $node, Environment $env): Node
    {
        $arguments = $node->getNode('arguments');
        $nameNode = null;

        foreach ($arguments as $key => $argument) {
            if ($key === '0' || $key === 0 || $key === 'name') {
                if ($nameNode !== null) {
                    return $node;
                }
                $nameNode = $argument;

                continue;
            }

            if ($key === '1' || $key === 1 || $key === 'ignore_missing') {
                if (!$argument instanceof ConstantExpression) {
                    return $node;
                }

                continue;
            }

            return $node;
        }

        if (!$nameNode instanceof ConstantExpression) {
            return $node;
        }

        $name = $nameNode->getAttribute('value');
        if (!\is_string($name) || !str_ends_with($name, '.svg')) {
            return $node;
        }

        try {
            $svg = $env->getLoader()->getSourceContext($name)->getCode();
        } catch (LoaderError) {
            return $node;
        }

        return new ConstantExpression($svg, $node->getTemplateLine());
    }

    /**
     * @return array<string, AbstractExpression>|null
     */
    private function extractAllowedVariables(ArrayExpression $variables): ?array
    {
        $result = [];

        foreach ($variables->getKeyValuePairs() as $pair) {
            $key = $pair['key'];
            $value = $pair['value'];

            if (!$key instanceof ConstantExpression || !$value instanceof AbstractExpression || $value instanceof SpreadUnary) {
                return null;
            }

            $keyName = $key->getAttribute('value');
            if (!\is_string($keyName) || !isset(self::ALLOWED_KEYS[$keyName])) {
                return null;
            }

            $result[$keyName] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, AbstractExpression> $variables
     */
    private function extractConstantString(array $variables, string $key): ?string
    {
        if (!\array_key_exists($key, $variables)) {
            return null;
        }

        $expr = $variables[$key];
        if (!$expr instanceof ConstantExpression) {
            return null;
        }

        $value = $expr->getAttribute('value');

        return \is_string($value) ? $value : null;
    }
}
