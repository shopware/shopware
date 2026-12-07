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

    /**
     * @param list<string> $expected
     */
    #[DataProvider('multiPathTemplateProvider')]
    public function testParserResolvesEachPathOfMultiPathValues(string $template, array $expected): void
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
    public static function multiPathTemplateProvider(): iterable
    {
        yield 'conditional set value is not glued to its condition' => [
            <<<'TWIG'
{% set url = product.cover ? product.cover.media.url : '' %}{{ url }}
{% for option in product.options %}
    {% set group = option.group ? option.group.name : '' %}{{ group }}
{% endfor %}
TWIG,
            [
                'product.cover',
                'product.cover.media.url',
                'product.options',
                'product.options.group',
                'product.options.group.name',
            ],
        ];

        yield 'attribute of a fallback set value resolves against each path' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.mediaFolder.name }}',
            [
                'product.cover.media',
                'product.cover.media.mediaFolder.name',
                'product.manufacturer.media',
                'product.manufacturer.media.mediaFolder.name',
            ],
        ];

        yield 'attribute after the first filter resolves against each fallback path' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.thumbnails|first.url }}',
            [
                'product.cover.media',
                'product.cover.media.thumbnails.url',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails.url',
            ],
        ];

        yield 'attribute after the last filter resolves against each fallback path' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.thumbnails|last.url }}',
            [
                'product.cover.media',
                'product.cover.media.thumbnails.url',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails.url',
            ],
        ];

        yield 'attribute after chained filters resolves against each fallback path' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{{ media.thumbnails|slice(0, 1)|first.url }}',
            [
                'product.cover.media',
                'product.cover.media.thumbnails.url',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails.url',
            ],
        ];

        yield 'attribute after the first filter resolves against each ternary branch' => [
            '{% set media = product.cover ? product.cover.media : product.manufacturer.media %}{{ media.thumbnails|first.url }}',
            [
                'product.cover',
                'product.cover.media',
                'product.cover.media.thumbnails.url',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails.url',
            ],
        ];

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

        yield 'attribute after a filter on a ternary set value with a null branch resolves against the other branch' => [
            '{% set media = product.cover ? product.cover.media : null %}{{ media.thumbnails|first.url }}',
            [
                'product.cover',
                'product.cover.media',
                'product.cover.media.thumbnails.url',
            ],
        ];

        yield 'attribute of a short ternary resolves against each operand' => [
            '{{ (product.cover ?: product.manufacturer).media.url }}',
            [
                'product.cover.media.url',
                'product.manufacturer.media.url',
            ],
        ];

        yield 'filter argument that is only read stays a separate path' => [
            '{{ (product.media|slice(0, product.stock)|first).media.url }}',
            [
                'product.media.media.url',
                'product.stock',
            ],
        ];

        yield 'attribute after the merge filter resolves against the input and the merged value' => [
            '{{ (product.media|merge(product.parent.media)|first).media.url }}',
            [
                'product.media.media.url',
                'product.parent.media.media.url',
            ],
        ];

        yield 'set value with the merge filter keeps the input and the merged value' => [
            '{% set images = product.media|merge(product.parent.media) %}{{ (images|first).media.url }}',
            [
                'product.media',
                'product.media.media.url',
                'product.parent.media',
                'product.parent.media.media.url',
            ],
        ];

        yield 'for loop over the merge filter resolves against the input and the merged value' => [
            '{% for image in product.media|merge(product.parent.media) %}{{ image.media.url }}{% endfor %}',
            [
                'product.media',
                'product.media.media.url',
                'product.parent.media',
                'product.parent.media.media.url',
            ],
        ];

        yield 'for loop over the default filter after another filter resolves against the input and the default value' => [
            '{% for image in product.media|slice(0, 3)|default(product.parent.media) %}{{ image.media.url }}{% endfor %}',
            [
                'product.media',
                'product.media.media.url',
                'product.parent.media',
                'product.parent.media.media.url',
            ],
        ];

        yield 'set value with the reduce filter keeps the input and the initial value' => [
            '{% set brand = product.media|reduce((carry, item) => carry, product.manufacturer) %}{{ brand.media.url }}',
            [
                'product.manufacturer',
                'product.manufacturer.media.url',
                'product.media',
                'product.media.media.url',
            ],
        ];

        yield 'for loop over the batch filter resolves against the input and the fill value' => [
            '{% for row in product.media|batch(3, product.cover) %}{% for image in row %}{{ image.media.url }}{% endfor %}{% endfor %}',
            [
                'product.cover',
                'product.cover.media.url',
                'product.media',
                'product.media.media.url',
            ],
        ];

        yield 'dynamic attribute is appended to the path of its target' => [
            '{{ product[field].name }}',
            [
                'product.field.name',
            ],
        ];

        yield 'method arguments are appended to the path of the method' => [
            '{{ product.getFoo(bar.baz).name }}',
            [
                'product.getFoo.bar.baz.name',
            ],
        ];

        yield 'dynamic attribute of a literal is still read' => [
            '{{ {"a": "Foo", "b": "Bar"}[product.manufacturer.name] }}',
            [
                'product.manufacturer.name',
            ],
        ];

        yield 'method arguments on a target without a path are still read' => [
            '{{ date("now").format(product.manufacturer.name) }}',
            [
                'product.manufacturer.name',
            ],
        ];

        yield 'attribute after an index keeps the path of the collection' => [
            '{{ product.options[0].group.name }}',
            [
                'product.options.group.name',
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

        yield 'variable without a path adds no path to a fallback' => [
            '{% set fallback = null %}{{ (product.cover ?: fallback).media.url }}',
            [
                'product.cover.media.url',
            ],
        ];

        yield 'set reads its value before it assigns the name' => [
            '{% set entry = product.manufacturer %}{% set entry = entry.media ? product.cover : null %}{{ entry.position }}',
            [
                'product.cover',
                'product.cover.position',
                'product.manufacturer',
                'product.manufacturer.media',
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

        yield 'for loop over a fallback set value resolves against each path' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{% for f in media.thumbnails %}{{ f.url }}{% endfor %}',
            [
                'product.cover.media',
                'product.cover.media.thumbnails',
                'product.cover.media.thumbnails.url',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails',
                'product.manufacturer.media.thumbnails.url',
            ],
        ];

        yield 'for loop over a filtered fallback set value resolves against each path' => [
            '{% set media = product.cover.media ?? product.manufacturer.media %}{% for t in media.thumbnails|slice(0, 1) %}{{ t.width }}{% endfor %}',
            [
                'product.cover.media',
                'product.cover.media.thumbnails',
                'product.cover.media.thumbnails.width',
                'product.manufacturer.media',
                'product.manufacturer.media.thumbnails',
                'product.manufacturer.media.thumbnails.width',
            ],
        ];

        yield 'for loop over a multi-path variable resolves against each path' => [
            '{% set items = product.options ?? product.parent.options %}{% for o in items %}{{ o.group.name }}{% endfor %}',
            [
                'product.options',
                'product.options.group.name',
                'product.parent.options',
                'product.parent.options.group.name',
            ],
        ];
    }
}
