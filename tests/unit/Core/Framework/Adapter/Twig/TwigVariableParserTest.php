<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @param list<string> $expected
     */
    #[DataProvider('multiValueAccessProvider')]
    public function testParserResolvesEachValueOfTheAccessedExpression(string $template, array $expected): void
    {
        $parser = new TwigVariableParser(new Environment(new ArrayLoader([])));

        $variables = $parser->parse($template);

        sort($expected);
        sort($variables);

        static::assertSame($expected, $variables);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function multiValueAccessProvider(): iterable
    {
        yield 'attribute after the default filter resolves against each fallback path' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.mediaFolder|default(null).name }}',
            [
                'product.cover.media',
                'product.cover.media.mediaFolder.name',
                'product.manufacturer.media',
                'product.manufacturer.media.mediaFolder.name',
            ],
        ];

        yield 'attribute after the default and first filters resolves against each fallback path' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{{ (media.thumbnails|default([])|first).url }}',
            [
                'product.cover.media',
                'product.cover.media.thumbnails.url',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails.url',
            ],
        ];

        yield 'attribute after a default filter value also resolves against the default value' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{{ (media.thumbnails|default(product.media)).url }}',
            [
                'product.cover.media',
                'product.cover.media.thumbnails.url',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails.url',
                'product.media.url',
            ],
        ];

        yield 'attribute of a ternary over a fallback set value resolves against each branch' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{{ (media.thumbnails ? media.thumbnails|first : null).url }}',
            [
                'product.cover.media',
                'product.cover.media.thumbnails.url',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails.url',
            ],
        ];

        yield 'attribute of a ternary keeps the condition as a separate read' => [
            '{{ (product.cover ? product.cover.media : product.manufacturer.media).url }}',
            [
                'product.cover',
                'product.cover.media.url',
                'product.manufacturer.media.url',
            ],
        ];

        yield 'attribute of a short ternary resolves against each operand' => [
            '{{ (product.cover ?: product.manufacturer).media.url }}',
            [
                'product.cover.media.url',
                'product.manufacturer.media.url',
            ],
        ];

        yield 'attribute after the merge filter resolves against the input and the merged value' => [
            '{{ (product.media|merge(product.parent.media)|first).media.url }}',
            [
                'product.media.media.url',
                'product.parent.media.media.url',
            ],
        ];

        yield 'variable without a path adds no attribute path to a fallback' => [
            '{% set fallback = null %}{{ (product.cover ?: fallback).media.url }}',
            [
                'product.cover.media.url',
            ],
        ];

        yield 'attribute of a literal keeps each path of its dynamic index' => [
            '{{ ["no", "yes"][(product.cover ?: product.manufacturer).media.url ? 1 : 0] }}',
            [
                'product.cover.media.url',
                'product.manufacturer.media.url',
            ],
        ];

        yield 'multi-target set assigns the values by position' => [
            '{% set foo, bar = product.cover, product.manufacturer %}{{ foo.media.url }}{{ bar.name }}',
            [
                'product.cover',
                'product.cover.media.url',
                'product.manufacturer',
                'product.manufacturer.name',
            ],
        ];

        yield 'multi-target set does not extend the other value' => [
            '{% set parent, cover = product, product.cover %}{{ cover.media.url }}',
            [
                'product',
                'product.cover',
                'product.cover.media.url',
            ],
        ];

        yield 'multi-target set reads all values before it assigns them' => [
            '{% set main, other = product.cover, product.manufacturer %}{% set main, other = other, main %}{{ main.name }}{{ other.media.url }}',
            [
                'product.cover',
                'product.cover.media.url',
                'product.manufacturer',
                'product.manufacturer.name',
            ],
        ];
    }
}
