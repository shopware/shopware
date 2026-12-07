<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TwigVariableParser;
use Shopware\Core\Framework\Log\Package;
use Twig\Environment;
use Twig\Extension\DebugExtension;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigVariableParser::class)]
class TwigVariableParserTest extends TestCase
{
    public function testParser(): void
    {
        $template = <<<TWIG
{% if product.price.gross == null %}
    {{ dump(product.prices) }}
{% endif %}

{{ product.name|striptags(product.stock) }}

{% set temp = product.translated.name %}

{% set temp = product.manufacturer.cover.id %}

{% include 'content.html.twig' with {'foo': 'bar', 'media': product.media} %}

TWIG;

        $twig = new Environment(new ArrayLoader([]));
        $twig->addExtension(new DebugExtension());
        $parser = new TwigVariableParser($twig);

        $variables = $parser->parse($template);

        $expected = [
            'product.price.gross',
            'product.prices',
            'product.name',
            'product.stock',
            'product.translated.name',
            'product.manufacturer.cover.id',
            'product.media',
        ];

        sort($expected);
        sort($variables);

        static::assertSame($expected, $variables);
    }

    public function testParserHandlesAssociationsInLoops(): void
    {
        $template = <<<TWIG
{{ product.name|striptags(product.stock) }}

{% for option in product.options %}
    {{ option.group.name }}
{% endfor %}

{% for options in product.options %}
    {{ options.group.name }}
{% endfor %}

{% for option in product.options %}
    {{ foo.group.name }}
{% endfor %}

{% for foo in product.foo|sort((a, b) => a.position <=> b.position) %}
    {{ foo.bar.baz }}
{% endfor %}

{% set foo = product.test %}
{% for bar in foo %}
    {% set baz = bar.shop %}
    {{ baz.ware }}
{% endfor %}

TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);

        $expected = [
            'foo.group.name',
            'product.name',
            'product.options',
            'product.options.group.name',
            'product.stock',
            'product.foo',
            'product.foo.bar.baz',
            'product.test',
            'product.test.shop',
            'product.test.shop.ware',
        ];

        sort($expected);
        sort($variables);

        static::assertSame($expected, $variables);
    }

    public function testParserDoesNotConcatenateConditionalSetValues(): void
    {
        $template = <<<TWIG
{% set url = product.cover ? product.cover.media.url : '' %}{{ url }}
{% for option in product.options %}
    {% set group = option.group ? option.group.name : '' %}{{ group }}
{% endfor %}

TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);

        $expected = [
            'product.cover',
            'product.cover.media.url',
            'product.options',
            'product.options.group',
            'product.options.group.name',
        ];

        sort($expected);
        sort($variables);

        static::assertSame($expected, $variables);
    }

    public function testParserKeepsAllPathsOfFallbackSetValues(): void
    {
        $template = <<<TWIG
{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.mediaFolder.name }}

TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);

        $expected = [
            'product.cover.media',
            'product.cover.media.mediaFolder.name',
            'product.manufacturer.media',
            'product.manufacturer.media.mediaFolder.name',
        ];

        sort($expected);
        sort($variables);

        static::assertSame($expected, $variables);
    }

    public function testParserResolvesFirstFilteredAttributeAgainstEachFallbackPath(): void
    {
        $template = <<<TWIG
{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.thumbnails|first.url }}
TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);
        sort($variables);

        static::assertSame([
            'product.cover.media',
            'product.cover.media.thumbnails.url',
            'product.manufacturer.media',
            'product.manufacturer.media.thumbnails.url',
        ], $variables);
    }

    public function testParserResolvesLastFilteredAttributeAgainstEachFallbackPath(): void
    {
        $template = <<<TWIG
{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.thumbnails|last.url }}
TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);
        sort($variables);

        static::assertSame([
            'product.cover.media',
            'product.cover.media.thumbnails.url',
            'product.manufacturer.media',
            'product.manufacturer.media.thumbnails.url',
        ], $variables);
    }

    public function testParserResolvesChainedFilteredAttributeAgainstEachFallbackPath(): void
    {
        $template = <<<TWIG
{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.thumbnails|slice(0, 1)|first.url }}
TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);
        sort($variables);

        static::assertSame([
            'product.cover.media',
            'product.cover.media.thumbnails.url',
            'product.manufacturer.media',
            'product.manufacturer.media.thumbnails.url',
        ], $variables);
    }

    public function testParserResolvesFirstFilteredAttributeAgainstTernaryResultPaths(): void
    {
        $template = <<<TWIG
{% set media = product.cover ? product.cover.media : product.manufacturer.media %}{{ media.thumbnails|first.url }}
TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);
        sort($variables);

        static::assertSame([
            'product.cover',
            'product.cover.media',
            'product.cover.media.thumbnails.url',
            'product.manufacturer.media',
            'product.manufacturer.media.thumbnails.url',
        ], $variables);
    }

    public function testParserResolvesForLoopOverFallbackSetValuesAgainstEachPath(): void
    {
        $template = <<<TWIG
{% set media = product.cover.media ?? product.manufacturer.media %}{% for f in media.thumbnails %}{{ f.url }}{% endfor %}

TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);

        $expected = [
            'product.cover.media',
            'product.cover.media.thumbnails',
            'product.cover.media.thumbnails.url',
            'product.manufacturer.media',
            'product.manufacturer.media.thumbnails',
            'product.manufacturer.media.thumbnails.url',
        ];

        sort($expected);
        sort($variables);

        static::assertSame($expected, $variables);
    }

    public function testParserResolvesForLoopOverFilteredFallbackSetValuesAgainstEachPath(): void
    {
        $template = <<<TWIG
{% set media = product.cover.media ?? product.manufacturer.media %}{% for t in media.thumbnails|slice(0, 1) %}{{ t.width }}{% endfor %}

TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);

        $expected = [
            'product.cover.media',
            'product.cover.media.thumbnails',
            'product.cover.media.thumbnails.width',
            'product.manufacturer.media',
            'product.manufacturer.media.thumbnails',
            'product.manufacturer.media.thumbnails.width',
        ];

        sort($expected);
        sort($variables);

        static::assertSame($expected, $variables);
    }

    public function testParserResolvesForLoopOverMultiPathVariable(): void
    {
        $template = <<<TWIG
{% set items = product.options ?? product.parent.options %}{% for o in items %}{{ o.group.name }}{% endfor %}

TWIG;

        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);

        $expected = [
            'product.options',
            'product.options.group.name',
            'product.parent.options',
            'product.parent.options.group.name',
        ];

        sort($expected);
        sort($variables);

        static::assertSame($expected, $variables);
    }
}
