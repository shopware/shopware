<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Twig\Node;

use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\Twig\Extension\IconCacheTwigFilter;
use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\IncludeNode;
use Twig\Node\Node;
use Twig\Node\NodeOutputInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[YieldReady]
final class StaticIconNode extends Node implements NodeOutputInterface
{
    public const STYLE_KEYS = ['size', 'color', 'rotation', 'flip', 'class'];

    /**
     * @param array<string, string> $staticStyles Map of style key to HTML-escaped class suffix, or '' when statically empty
     */
    public function __construct(
        string $escapedName,
        string $pack,
        bool $packExplicit,
        bool $namespaceExplicit,
        bool $only,
        string $svg,
        ?string $iconId,
        string $strippedSvg,
        array $staticStyles,
        ArrayExpression $variables,
        ?IncludeNode $fallback,
        int $lineno,
    ) {
        $nodes = $fallback !== null
            ? ['fallback' => $fallback]
            : ['variables' => $variables];

        parent::__construct(
            $nodes,
            [
                'escaped_name' => $escapedName,
                'pack' => $pack,
                'pack_explicit' => $packExplicit,
                'namespace_explicit' => $namespaceExplicit,
                'only' => $only,
                'svg' => $svg,
                'icon_id' => $iconId,
                'stripped_svg' => $strippedSvg,
                'static_styles' => $staticStyles,
            ],
            $lineno,
        );
    }

    public function compile(Compiler $compiler): void
    {
        $compiler->addDebugInfo($this);

        $escapedName = $this->getAttribute('escaped_name');
        \assert(\is_string($escapedName));
        $pack = $this->getAttribute('pack');
        \assert(\is_string($pack));
        $packExplicit = (bool) $this->getAttribute('pack_explicit');
        $namespaceExplicit = (bool) $this->getAttribute('namespace_explicit');
        $only = (bool) $this->getAttribute('only');
        $svg = $this->getAttribute('svg');
        \assert(\is_string($svg));
        $iconId = $this->getAttribute('icon_id');
        \assert($iconId === null || \is_string($iconId));
        $strippedSvg = $this->getAttribute('stripped_svg');
        \assert(\is_string($strippedSvg));
        /** @var array<string, string> $staticStyles */
        $staticStyles = $this->getAttribute('static_styles');

        $passedVariables = $this->extractPassedVariables();

        if ($this->hasNode('fallback')) {
            $compiler
                ->write('if ((isset($context["themeIconConfig"]) && (!\is_array($context["themeIconConfig"]) || \array_key_exists(')
                ->repr($pack)
                ->raw(', $context["themeIconConfig"])))');

            if (!$packExplicit) {
                $compiler->raw(' || \array_key_exists("pack", $context)');
            }

            if (!$namespaceExplicit) {
                $compiler->raw(' || \array_key_exists("namespace", $context)');
            }

            $compiler
                ->raw(") {\n")
                ->indent()
                ->subcompile($this->getNode('fallback'))
                ->outdent()
                ->write("} else {\n")
                ->indent();

            $this->compileFastPath($compiler, $escapedName, $only, $svg, $iconId, $strippedSvg, $staticStyles, $passedVariables);

            $compiler
                ->outdent()
                ->write("}\n");

            return;
        }

        $this->compileFastPath($compiler, $escapedName, $only, $svg, $iconId, $strippedSvg, $staticStyles, $passedVariables);
    }

    /**
     * @param array<string, string> $staticStyles
     * @param array<string, AbstractExpression> $passedVariables
     */
    private function compileFastPath(
        Compiler $compiler,
        string $escapedName,
        bool $only,
        string $svg,
        ?string $iconId,
        string $strippedSvg,
        array $staticStyles,
        array $passedVariables,
    ): void {
        $staticPrefix = '<span class="icon icon-' . $escapedName;
        $styleVar = null;

        foreach (self::STYLE_KEYS as $styleKey) {
            if (\array_key_exists($styleKey, $staticStyles)) {
                if ($staticStyles[$styleKey] !== '') {
                    $staticPrefix .= ' icon-' . $staticStyles[$styleKey];
                }

                continue;
            }

            if (!\array_key_exists($styleKey, $passedVariables) && $only) {
                continue;
            }

            if ($staticPrefix !== '') {
                $compiler->write('yield ')->repr($staticPrefix)->raw(";\n");
                $staticPrefix = '';
            }

            $styleVar ??= $compiler->getVarName();

            $compiler->write(\sprintf('if ((($%s = ', $styleVar));
            if (\array_key_exists($styleKey, $passedVariables)) {
                $compiler->subcompile($passedVariables[$styleKey]);
            } else {
                $compiler->raw('($context[')->repr($styleKey)->raw('] ?? null)');
            }
            $compiler
                ->raw(") != \"\")) {\n")
                ->indent()
                ->write(\sprintf('yield " icon-" . $this->env->getRuntime(\'Twig\\Runtime\\EscaperRuntime\')->escape($%s, "html", null, true);', $styleVar))
                ->raw("\n")
                ->outdent()
                ->write("}\n");
        }

        $ariaHiddenStatic = $this->resolveStaticAriaHidden($passedVariables, $only);
        $ariaLabelStatic = $this->resolveStaticAriaLabel($passedVariables, $only);

        if ($ariaHiddenStatic === true) {
            $staticPrefix .= "\" aria-hidden=\"true\">\n";
            $this->compileDirectSvgOutput($compiler, $staticPrefix, $svg, $iconId, $strippedSvg);

            return;
        }

        if ($ariaHiddenStatic === false) {
            $staticPrefix .= "\">\n";
            if ($ariaLabelStatic === '') {
                $this->compileDirectSvgOutput($compiler, $staticPrefix, $svg, $iconId, $strippedSvg);

                return;
            }

            if ($ariaLabelStatic !== null) {
                $replacement = '<svg aria-label="' . $ariaLabelStatic . '" ';
                if ($iconId === null) {
                    $compiler->write('yield ')->repr($staticPrefix . strtr($svg, ['<svg ' => $replacement]) . "\n        </span>")->raw(";\n");

                    return;
                }

                $compiler->write('yield ')->repr($staticPrefix)->raw(' . \strtr(');
                $this->compileSvgExpression($compiler, $svg, $iconId, $strippedSvg);
                $compiler->raw(', ["<svg " => ')->repr($replacement)->raw(']) . ')->repr("\n        </span>")->raw(";\n");

                return;
            }

            $svgVar = $compiler->getVarName();
            $ariaLabelVar = $compiler->getVarName();

            $compiler->write('yield ')->repr($staticPrefix)->raw(";\n");
            $compiler->write(\sprintf('$%s = ', $svgVar));
            $this->compileSvgExpression($compiler, $svg, $iconId, $strippedSvg);
            $compiler->raw(";\n");

            $compiler->write(\sprintf('if (($%s = ', $ariaLabelVar));
            $this->compileAriaLabelExpression($compiler, $passedVariables);
            $compiler
                ->raw(")) {\n")
                ->indent()
                ->write(\sprintf('yield \strtr($%s, ["<svg " => ("<svg aria-label=\"" . $%s . "\" ")]) . ', $svgVar, $ariaLabelVar))
                ->repr("\n        </span>")
                ->raw(";\n")
                ->outdent()
                ->write("} else {\n")
                ->indent()
                ->write(\sprintf('yield $%s . ', $svgVar))
                ->repr("\n        </span>")
                ->raw(";\n")
                ->outdent()
                ->write("}\n");

            return;
        }

        if ($staticPrefix !== '') {
            $compiler->write('yield ')->repr($staticPrefix)->raw(";\n");
        }

        $ariaHiddenVar = $compiler->getVarName();
        $svgVar = $compiler->getVarName();

        $compiler->write(\sprintf('$%s = ', $ariaHiddenVar));
        if (\array_key_exists('ariaHidden', $passedVariables)) {
            $compiler->subcompile($passedVariables['ariaHidden']);
        } else {
            $compiler->raw('(\array_key_exists("ariaHidden", $context) ? $context["ariaHidden"] : true)');
        }
        $compiler->raw(";\n");

        $compiler->write(\sprintf('$%s = ', $svgVar));
        $this->compileSvgExpression($compiler, $svg, $iconId, $strippedSvg);
        $compiler->raw(";\n");

        $compiler
            ->write(\sprintf("if (\$%s) {\n", $ariaHiddenVar))
            ->indent()
            ->write('yield ')->repr("\" aria-hidden=\"true\">\n")->raw(\sprintf(' . $%s . ', $svgVar))->repr("\n        </span>")->raw(";\n")
            ->outdent();

        if ($ariaLabelStatic === '') {
            $compiler
                ->write("} else {\n")
                ->indent()
                ->write('yield ')->repr("\">\n")->raw(\sprintf(' . $%s . ', $svgVar))->repr("\n        </span>")->raw(";\n")
                ->outdent()
                ->write("}\n");

            return;
        }

        if ($ariaLabelStatic !== null) {
            $replacement = '<svg aria-label="' . $ariaLabelStatic . '" ';
            $compiler
                ->write("} else {\n")
                ->indent()
                ->write('yield ')->repr("\">\n")->raw(\sprintf(' . \strtr($%s, ["<svg " => ', $svgVar))->repr($replacement)->raw(']) . ')->repr("\n        </span>")->raw(";\n")
                ->outdent()
                ->write("}\n");

            return;
        }

        $ariaLabelVar = $compiler->getVarName();
        $compiler->write(\sprintf('} elseif (($%s = ', $ariaLabelVar));
        $this->compileAriaLabelExpression($compiler, $passedVariables);
        $compiler
            ->raw(")) {\n")
            ->indent()
            ->write('yield ')->repr("\">\n")->raw(\sprintf(' . \strtr($%s, ["<svg " => ("<svg aria-label=\"" . $%s . "\" ")]) . ', $svgVar, $ariaLabelVar))->repr("\n        </span>")->raw(";\n")
            ->outdent()
            ->write("} else {\n")
            ->indent()
            ->write('yield ')->repr("\">\n")->raw(\sprintf(' . $%s . ', $svgVar))->repr("\n        </span>")->raw(";\n")
            ->outdent()
            ->write("}\n");
    }

    private function compileDirectSvgOutput(
        Compiler $compiler,
        string $staticPrefix,
        string $svg,
        ?string $iconId,
        string $strippedSvg,
    ): void {
        if ($iconId === null) {
            $compiler->write('yield ')->repr($staticPrefix . $svg . "\n        </span>")->raw(";\n");

            return;
        }

        $compiler->write('yield ')->repr($staticPrefix)->raw(' . ');
        $this->compileSvgExpression($compiler, $svg, $iconId, $strippedSvg);
        $compiler->raw(' . ')->repr("\n        </span>")->raw(";\n");
    }

    private function compileSvgExpression(Compiler $compiler, string $svg, ?string $iconId, string $strippedSvg): void
    {
        if ($iconId === null) {
            $compiler->repr($svg);

            return;
        }

        $compiler
            ->raw('\\' . IconCacheTwigFilter::class . '::resolveIcon(')
            ->repr($svg)
            ->raw(', ')
            ->repr($iconId)
            ->raw(', ')
            ->repr($strippedSvg)
            ->raw(')');
    }

    /**
     * @param array<string, AbstractExpression> $passedVariables
     */
    private function compileAriaLabelExpression(Compiler $compiler, array $passedVariables): void
    {
        if (\array_key_exists('ariaLabel', $passedVariables)) {
            $compiler->subcompile($passedVariables['ariaLabel']);

            return;
        }

        $compiler->raw('($context["ariaLabel"] ?? null)');
    }

    /**
     * @param array<string, AbstractExpression> $passedVariables
     */
    private function resolveStaticAriaHidden(array $passedVariables, bool $only): ?bool
    {
        if (\array_key_exists('ariaHidden', $passedVariables)) {
            $expr = $passedVariables['ariaHidden'];
            if ($expr instanceof ConstantExpression) {
                return (bool) $expr->getAttribute('value');
            }

            return null;
        }

        return $only ? true : null;
    }

    /**
     * @param array<string, AbstractExpression> $passedVariables
     */
    private function resolveStaticAriaLabel(array $passedVariables, bool $only): ?string
    {
        if (\array_key_exists('ariaLabel', $passedVariables)) {
            $expr = $passedVariables['ariaLabel'];
            if ($expr instanceof ConstantExpression) {
                $value = $expr->getAttribute('value');
                if (!$value) {
                    return '';
                }

                if (\is_scalar($value)) {
                    return (string) $value;
                }
            }

            return null;
        }

        return $only ? '' : null;
    }

    /**
     * @return array<string, AbstractExpression>
     */
    private function extractPassedVariables(): array
    {
        $variables = $this->hasNode('fallback')
            ? $this->getNode('fallback')->getNode('variables')
            : $this->getNode('variables');

        \assert($variables instanceof ArrayExpression);

        $passed = [];
        foreach ($variables->getKeyValuePairs() as $pair) {
            $key = $pair['key'];
            $value = $pair['value'];
            \assert($key instanceof ConstantExpression && $value instanceof AbstractExpression);
            $keyName = $key->getAttribute('value');
            \assert(\is_string($keyName));
            $passed[$keyName] = $value;
        }

        return $passed;
    }
}
