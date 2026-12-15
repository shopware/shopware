<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Twig\Node;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\Twig\Extension\IconCacheTwigFilter;
use Shopware\Storefront\Framework\Twig\Node\StaticIconNode;
use Twig\Compiler;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\Variable\ContextVariable;
use Twig\Node\IncludeNode;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(StaticIconNode::class)]
class StaticIconNodeTest extends TestCase
{
    public function testCompileOnlyStaticIconWithoutIdEmitsSingleYieldWithoutFallback(): void
    {
        $variables = new ArrayExpression([
            new ConstantExpression('name', 1),
            new ConstantExpression('star', 1),
            new ConstantExpression('size', 1),
            new ConstantExpression('xs', 1),
        ], 1);

        $node = new StaticIconNode(
            escapedName: 'star',
            pack: 'default',
            packExplicit: false,
            namespaceExplicit: false,
            only: true,
            svg: '<svg><path d="M0 0" /></svg>',
            iconId: null,
            strippedSvg: '<svg><path d="M0 0" /></svg>',
            staticStyles: ['size' => 'xs'],
            variables: $variables,
            fallback: null,
            lineno: 1,
        );

        $compiler = new Compiler(new Environment(new ArrayLoader()));
        $compiler->compile($node);
        $source = $compiler->getSource();

        static::assertStringNotContainsString('themeIconConfig', $source);
        static::assertStringNotContainsString(IconCacheTwigFilter::class, $source);
        static::assertSame(
            "// line 1\nyield \"<span class=\\\"icon icon-star icon-xs\\\" aria-hidden=\\\"true\\\">\n<svg><path d=\\\"M0 0\\\" /></svg>\n        </span>\";\n",
            $source,
        );
    }

    public function testCompileWithFallbackAndDynamicStyleUsesIconCacheAndCachedEscaper(): void
    {
        $variables = new ArrayExpression([
            new ConstantExpression('name', 1),
            new ConstantExpression('star', 1),
            new ConstantExpression('pack', 1),
            new ConstantExpression('solid', 1),
            new ConstantExpression('size', 1),
            new ContextVariable('size', 1),
        ], 1);

        $fallback = new IncludeNode(
            new ConstantExpression('@Storefront/storefront/utilities/icon.html.twig', 1),
            $variables,
            false,
            false,
            1,
        );

        $node = new StaticIconNode(
            escapedName: 'star',
            pack: 'solid',
            packExplicit: true,
            namespaceExplicit: false,
            only: false,
            svg: '<svg><defs><path id="icons-solid-star" /></defs><use xlink:href="#icons-solid-star" /></svg>',
            iconId: 'icons-solid-star',
            strippedSvg: '<svg><use xlink:href="#icons-solid-star" /></svg>',
            staticStyles: [],
            variables: $variables,
            fallback: $fallback,
            lineno: 1,
        );

        $twig = new TwigEnvironment(new ArrayLoader());
        $source = $twig->compile($node);

        static::assertStringContainsString('themeIconConfig', $source);
        static::assertStringNotContainsString('\array_key_exists("pack", $context)', $source, 'Explicit pack should not emit an outer-context pack guard');
        static::assertStringContainsString('\array_key_exists("namespace", $context)', $source);
        static::assertStringContainsString(IconCacheTwigFilter::class . '::resolveIcon(', $source);
        static::assertStringContainsString(CachedEscaperRuntime::class . '::escape(', $source);
    }
}
