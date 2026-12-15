<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Twig\NodeVisitor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\Extension\FeatureFlagExtension;
use Shopware\Core\Framework\Adapter\Twig\Extension\NodeExtension;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Storefront\Framework\Twig\Extension\IconCacheTwigFilter;
use Shopware\Storefront\Framework\Twig\IconExtension;
use Shopware\Storefront\Framework\Twig\NodeVisitor\IconOptimizerNodeVisitor;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Loader\ArrayLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * @internal
 *
 * @phpstan-import-type FeatureFlagConfig from Feature
 */
#[Package('discovery')]
#[CoversClass(IconOptimizerNodeVisitor::class)]
class IconOptimizerNodeVisitorTest extends TestCase
{
    use EnvTestBehaviour;

    private const OPTIMIZATION_FLAG = 'TWIG_COMPILE_TIME_OPTIMIZATION';

    private const ICON_TEMPLATE_NAME = '@Storefront/storefront/utilities/icon.html.twig';

    private const ICON_TEMPLATE = <<<'TWIG'
{# @sw-package framework #}

{%- block utilities_icon -%}
    {% set styles = [ size, color, rotation, flip, class ] %}

    {%- if pack is not defined -%}
        {% set pack = 'default' %}
    {%- endif -%}

    {%- if namespace is not defined -%}
        {% set namespace = 'Storefront' %}
    {%- endif -%}

    {%- if ariaHidden is not defined -%}
        {% set ariaHidden = true %}
    {%- endif -%}

    {%- if themeIconConfig[pack] is defined -%}
        {%- set nameCls = "icon-#{ pack } icon-#{ pack }-#{ name }" -%}
        {%- set icon = source('@' ~ themeIconConfig[pack].namespace ~ '/' ~ themeIconConfig[pack].path ~'/'~ name ~ '.svg', ignore_missing = true) -%}
    {%- else -%}
        {%- set nameCls = "icon-#{ name }" -%}
        {%- set icon = source('@' ~ namespace ~ '/assets/icon/'~ pack ~'/'~ name ~'.svg', ignore_missing = true) -%}
    {%- endif -%}

    {%- block utilities_icon_container -%}
        <span class="icon {{ nameCls }}{% for entry in styles %}{% if entry != '' %} icon-{{ entry }}{% endif %}{% endfor %}"{% if ariaHidden %} aria-hidden="true"{% endif %}>
            {%~ block utilities_icon_icon -%}
                {%- if ariaLabel and not ariaHidden -%}
                    {{ icon|sw_icon_cache|replace({'<svg ': '<svg aria-label="'~ariaLabel~'" '})|raw }}
                {%- else -%}
                    {{ icon|sw_icon_cache|raw }}
                {%- endif -%}
            {%- endblock ~%}
        </span>
    {%- endblock -%}
{%- endblock -%}
TWIG;

    private const STAR_DEFAULT_SVG = '<svg xmlns="http://www.w3.org/2000/svg"><defs><path id="icons-default-star" d="M1 1" /></defs><use xlink:href="#icons-default-star" /></svg>';
    private const STAR_SOLID_SVG = '<svg xmlns="http://www.w3.org/2000/svg"><defs><path id="icons-solid-star" d="M2 2" /></defs><use xlink:href="#icons-solid-star" /></svg>';
    private const STAR_SOLID_STRIPPED_SVG = '<svg xmlns="http://www.w3.org/2000/svg"><use xlink:href="#icons-solid-star" /></svg>';
    private const PLAIN_SVG = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M3 3" /></svg>';
    private const CUSTOM_NAMESPACE_SVG = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M4 4" /></svg>';
    private const THEME_OVERRIDE_SVG = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M5 5" /></svg>';

    /**
     * @var array<string, FeatureFlagConfig>
     */
    private array $featureConfigBackup;

    private static int $templateCounter = 0;

    protected function setUp(): void
    {
        $this->featureConfigBackup = Feature::getRegisteredFeatures();

        Feature::resetRegisteredFeatures();
        Feature::registerFeatures([
            self::OPTIMIZATION_FLAG => ['default' => false],
            'INACTIVE_FEATURE' => ['default' => false],
        ]);

        $this->setEnvVars([
            'FEATURE_ALL' => 'false',
            self::OPTIMIZATION_FLAG => '1',
            'INACTIVE_FEATURE' => 'false',
        ]);

        IconCacheTwigFilter::disable();
    }

    protected function tearDown(): void
    {
        IconCacheTwigFilter::disable();
        Feature::resetRegisteredFeatures();
        Feature::registerFeatures($this->featureConfigBackup);
    }

    public function testStaticIconIsEmbeddedAtCompileTimeWithoutRuntimeLoaderLookups(): void
    {
        $loader = new ArrayLoader($this->buildTemplates([
            'index.html.twig' => '{% sw_icon \'star\' style { pack: \'solid\', size: \'xs\' } %}',
        ]));

        $twig = $this->createTwig($loader, optimized: true);
        $template = $twig->load('index.html.twig');

        // Mutate the SVG after compilation to prove rendering uses the compile-time embedded source
        $loader->setTemplate('@Storefront/assets/icon/solid/star.svg', '<svg>changed-at-runtime</svg>');

        $rendered = $template->render([]);
        static::assertStringContainsString(self::STAR_SOLID_SVG, $rendered);
        static::assertStringNotContainsString('changed-at-runtime', $rendered);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('iconRenderingParityProvider')]
    public function testOptimizedOutputMatchesUnoptimizedIconTemplateByteForByte(string $templateSource, array $context): void
    {
        $unoptimized = $this->renderTemplate($templateSource, $context, optimized: false);
        $optimized = $this->renderTemplate($templateSource, $context, optimized: true);

        static::assertSame($unoptimized, $optimized);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function iconRenderingParityProvider(): iterable
    {
        yield 'default pack and namespace' => [
            '{% sw_icon \'star\' %}',
            [],
        ];

        yield 'explicit pack and constant styles' => [
            '{% sw_icon \'star\' style { class: \'custom-cls\', size: \'xs\', pack: \'solid\', color: \'review\', rotation: \'90\', flip: \'horizontal\' } %}',
            [],
        ];

        yield 'constant empty, false, null, zero, and special-char styles' => [
            '{% sw_icon \'star\' style { size: \'\', color: false, rotation: null, flip: 0, class: \'a"b<c>\' } %}',
            [],
        ];

        yield 'dynamic style expressions and outer-context style variables' => [
            '{% sw_icon \'star\' style { pack: \'solid\', size: dynamicSize } %}',
            ['dynamicSize' => 'sm', 'color' => '#fff', 'class' => 'outer"cls'],
        ];

        yield 'explicit ariaHidden false without ariaLabel' => [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: false } %}',
            [],
        ];

        yield 'explicit ariaHidden false with constant ariaLabel' => [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: false, ariaLabel: \'Rating star\' } %}',
            [],
        ];

        yield 'explicit ariaHidden false with dynamic ariaLabel' => [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: false, ariaLabel: label } %}',
            ['label' => 'Dynamic star'],
        ];

        yield 'explicit ariaHidden false with outer-context ariaLabel' => [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: false } %}',
            ['ariaLabel' => 'Outer label'],
        ];

        yield 'explicit ariaHidden true ignores ariaLabel' => [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: true, ariaLabel: \'Ignored\' } %}',
            [],
        ];

        yield 'outer-context ariaHidden false with constant ariaLabel' => [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaLabel: \'Visible star\' } %}',
            ['ariaHidden' => false],
        ];

        yield 'dynamic ariaHidden expression toggled false with dynamic ariaLabel' => [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: hidden, ariaLabel: label } %}',
            ['hidden' => false, 'label' => 'Dynamic label'],
        ];

        yield 'dynamic ariaHidden expression toggled true' => [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: hidden, ariaLabel: label } %}',
            ['hidden' => true, 'label' => 'Should be ignored'],
        ];

        yield 'custom namespace icon without id attribute' => [
            '{% sw_icon \'logo\' style { namespace: \'CustomPlugin\' } %}',
            [],
        ];

        yield 'plain svg without id and with ariaLabel' => [
            '{% sw_icon \'plain\' style { ariaHidden: false, ariaLabel: \'Plain icon\' } %}',
            [],
        ];

        yield 'explicit include with only ignores outer context and themeIconConfig' => [
            '{% include \'@Storefront/storefront/utilities/icon.html.twig\' with { name: \'star\', pack: \'solid\', size: \'sm\' } only %}',
            [
                'color' => 'outer-color',
                'ariaHidden' => false,
                'ariaLabel' => 'Outer label',
                'themeIconConfig' => ['solid' => ['namespace' => 'CustomTheme', 'path' => 'theme-icons']],
            ],
        ];

        yield 'explicit include with only and ariaHidden false' => [
            '{% include \'@Storefront/storefront/utilities/icon.html.twig\' with { name: \'plain\', ariaHidden: false } only %}',
            ['ariaLabel' => 'Outer label must be ignored'],
        ];
    }

    public function testDeduplicatesDefsWithIconCacheAndPreservesAriaLabelIsolation(): void
    {
        $templateSource = implode('', [
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: false, ariaLabel: \'First label\' } %}',
            '{% sw_icon \'star\' style { pack: \'solid\', ariaHidden: false, ariaLabel: \'Second label\' } %}',
            '{% set dynamicName = \'star\' %}',
            '{% sw_icon dynamicName style { pack: \'solid\' } %}',
            '{{ sw_icon_cache_disable() }}',
            '{% sw_icon \'star\' style { pack: \'solid\' } %}',
            '{{ sw_icon_cache_enable() }}',
            '{% sw_icon \'star\' style { pack: \'solid\' } %}',
        ]);

        IconCacheTwigFilter::enable();
        $unoptimized = $this->renderTemplate($templateSource, [], optimized: false);

        IconCacheTwigFilter::enable();
        $optimized = $this->renderTemplate($templateSource, [], optimized: true);

        static::assertSame($unoptimized, $optimized);
        static::assertStringContainsString('<svg aria-label="First label" ', $optimized);
        static::assertStringContainsString('<svg aria-label="Second label" ', $optimized);
        static::assertStringContainsString(self::STAR_SOLID_STRIPPED_SVG, $optimized);
        static::assertStringNotContainsString('aria-label="First label" aria-label="Second label"', $optimized);
    }

    public function testFallsBackToIconTemplateWhenThemeIconConfigMatchesPack(): void
    {
        $templateSource = '{% sw_icon \'star\' style { pack: \'solid\' } %}';
        $loader = new ArrayLoader($this->buildTemplates(['index.html.twig' => $templateSource]));

        $twig = $this->createTwig($loader, optimized: true);
        $template = $twig->load('index.html.twig');

        // Unrelated pack in themeIconConfig still uses the embedded Storefront SVG
        $loader->setTemplate('@Storefront/assets/icon/solid/star.svg', '<svg>mutated</svg>');
        $unrelated = $template->render([
            'themeIconConfig' => ['other' => ['namespace' => 'CustomTheme', 'path' => 'theme-icons']],
        ]);
        static::assertStringContainsString(self::STAR_SOLID_SVG, $unrelated);

        // Matching pack in themeIconConfig falls back to icon.html.twig and loads the theme SVG
        $matched = $template->render([
            'themeIconConfig' => ['solid' => ['namespace' => 'CustomTheme', 'path' => 'theme-icons']],
        ]);
        static::assertStringContainsString('class="icon icon-solid icon-solid-star"', $matched);
        static::assertStringContainsString(self::THEME_OVERRIDE_SVG, $matched);
    }

    public function testFallsBackWhenOuterContextDefinesOmittedPackOrNamespace(): void
    {
        $loader = new ArrayLoader($this->buildTemplates([
            'index.html.twig' => '{% sw_icon \'star\' %}',
        ]));

        $twig = $this->createTwig($loader, optimized: true);
        $template = $twig->load('index.html.twig');

        // Outer pack overrides the omitted pack default
        $withOuterPack = $template->render(['pack' => 'solid']);
        static::assertStringContainsString(self::STAR_SOLID_SVG, $withOuterPack);

        // Outer namespace overrides the omitted namespace default
        $withOuterNamespace = $template->render(['namespace' => 'CustomPlugin']);
        static::assertStringContainsString(self::CUSTOM_NAMESPACE_SVG, $withOuterNamespace);
    }

    public function testExplicitPackIgnoresOuterContextPack(): void
    {
        $loader = new ArrayLoader($this->buildTemplates([
            'index.html.twig' => '{% sw_icon \'star\' style { pack: \'solid\' } %}',
        ]));

        $twig = $this->createTwig($loader, optimized: true);
        $template = $twig->load('index.html.twig');
        $loader->setTemplate('@Storefront/assets/icon/solid/star.svg', '<svg>mutated</svg>');

        $rendered = $template->render(['pack' => 'default']);
        static::assertStringContainsString(self::STAR_SOLID_SVG, $rendered);
    }

    public function testSkipsOptimizationWhenIconTemplateIsOverridden(): void
    {
        $loader = new ArrayLoader($this->buildTemplates([
            'index.html.twig' => '{% sw_icon \'star\' %}',
            '@CustomPlugin/storefront/utilities/icon.html.twig' => '<i class="plugin-icon-{{ name }}"></i>',
        ]));

        $finder = static::createStub(TemplateFinder::class);
        $finder->method('find')->willReturnCallback(
            static fn (string $template): string => $template === self::ICON_TEMPLATE_NAME
                ? '@CustomPlugin/storefront/utilities/icon.html.twig'
                : $template
        );

        $twig = $this->createTwig($loader, optimized: true, finder: $finder);

        static::assertSame('<i class="plugin-icon-star"></i>', $twig->render('index.html.twig'));
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('unoptimizableIconProvider')]
    public function testLeavesDynamicOrUnsupportedIconCallsUnoptimized(string $templateSource, array $context): void
    {
        $loader = new ArrayLoader($this->buildTemplates(['index.html.twig' => $templateSource]));
        $twig = $this->createTwig($loader, optimized: true);
        $template = $twig->load('index.html.twig');

        $compiled = $twig->compileSource($loader->getSourceContext('index.html.twig'));
        static::assertStringNotContainsString(IconCacheTwigFilter::class . '::resolveIcon(', $compiled);

        $unoptimized = $this->renderTemplate($templateSource, $context, optimized: false);
        static::assertSame($unoptimized, $template->render($context));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function unoptimizableIconProvider(): iterable
    {
        yield 'dynamic icon name' => [
            '{% sw_icon iconName %}',
            ['iconName' => 'star'],
        ];

        yield 'dynamic pack' => [
            '{% sw_icon \'star\' style { pack: dynamicPack } %}',
            ['dynamicPack' => 'solid'],
        ];

        yield 'dynamic namespace' => [
            '{% sw_icon \'star\' style { namespace: dynamicNamespace } %}',
            ['dynamicNamespace' => 'Storefront'],
        ];

        yield 'missing svg asset' => [
            '{% sw_icon \'does-not-exist\' %}',
            [],
        ];

        yield 'unknown custom style key' => [
            '{% sw_icon \'star\' style { customKey: \'value\' } %}',
            [],
        ];

        yield 'spread expression in style hash' => [
            '{% sw_icon \'star\' style { ...extraStyles } %}',
            ['extraStyles' => ['pack' => 'solid']],
        ];

        yield 'explicit themeIconConfig passed in include variables' => [
            '{% include \'@Storefront/storefront/utilities/icon.html.twig\' with { name: \'star\', themeIconConfig: cfg } %}',
            ['cfg' => []],
        ];

        yield 'include with ignore missing' => [
            '{% include \'@Storefront/storefront/utilities/icon.html.twig\' ignore missing with { name: \'star\' } %}',
            [],
        ];
    }

    public function testEmbedsStaticSvgSourceFunctionCall(): void
    {
        $loader = new ArrayLoader($this->buildTemplates([
            'index.html.twig' => '{{ source(\'@Storefront/assets/icon/solid/star.svg\') }}|{{ source(\'@Storefront/assets/icon/default/plain.svg\', true) }}|{{ source(name = \'@Storefront/assets/icon/default/plain.svg\', ignore_missing = true) }}',
        ]));

        $twig = $this->createTwig($loader, optimized: true);
        $template = $twig->load('index.html.twig');

        $loader->setTemplate('@Storefront/assets/icon/solid/star.svg', '<svg>changed</svg>');
        $loader->setTemplate('@Storefront/assets/icon/default/plain.svg', '<svg>changed</svg>');

        static::assertSame(
            self::STAR_SOLID_SVG . '|' . self::PLAIN_SVG . '|' . self::PLAIN_SVG,
            $template->render([]),
        );
    }

    public function testSkipsSourceFunctionOptimizationForNonSvgDynamicOrMissingTargets(): void
    {
        $loader = new ArrayLoader($this->buildTemplates([
            'snippet.html.twig' => '<b>v1</b>',
            'index.html.twig' => '{{ source(\'snippet.html.twig\') }}|{{ source(dynamicPath) }}|{{ source(\'@Storefront/assets/icon/default/missing.svg\', true) }}',
        ]));

        $twig = $this->createTwig($loader, optimized: true);
        $template = $twig->load('index.html.twig');

        $loader->setTemplate('snippet.html.twig', '<b>v2</b>');
        $loader->setTemplate('@Storefront/assets/icon/solid/star.svg', '<svg>v2</svg>');

        static::assertSame(
            '<b>v2</b>|<svg>v2</svg>|',
            $template->render(['dynamicPath' => '@Storefront/assets/icon/solid/star.svg']),
        );
    }

    public function testRunsAfterFeatureCallOptimizerSoDeadFeatureBranchesAreNotLoaded(): void
    {
        $loader = new class(self::ICON_TEMPLATE) implements LoaderInterface {
            /**
             * @var list<string>
             */
            public array $requestedNames = [];

            public function __construct(private readonly string $iconTemplate)
            {
            }

            public function getSourceContext(string $name): Source
            {
                $this->requestedNames[] = $name;

                return match ($name) {
                    'index.html.twig' => new Source('{% if feature(\'INACTIVE_FEATURE\') %}{% sw_icon \'dead\' %}{% else %}live{% endif %}', $name),
                    '@Storefront/storefront/utilities/icon.html.twig' => new Source($this->iconTemplate, $name),
                    default => throw new LoaderError('Missing: ' . $name),
                };
            }

            public function getCacheKey(string $name): string
            {
                return $name;
            }

            public function isFresh(string $name, int $time): bool
            {
                return true;
            }

            public function exists(string $name): bool
            {
                return $name === 'index.html.twig' || $name === '@Storefront/storefront/utilities/icon.html.twig';
            }
        };

        $twig = $this->createTwig($loader, optimized: true);
        $twig->addExtension(new FeatureFlagExtension());

        static::assertSame('live', $twig->render('index.html.twig'));
        static::assertNotContains('@Storefront/assets/icon/default/dead.svg', $loader->requestedNames);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function renderTemplate(string $templateSource, array $context, bool $optimized): string
    {
        $loader = new ArrayLoader($this->buildTemplates(['index.html.twig' => $templateSource]));

        return $this->createTwig($loader, $optimized)->render('index.html.twig', $context);
    }

    private function createTwig(
        LoaderInterface $loader,
        bool $optimized,
        ?TemplateFinder $finder = null,
    ): Environment {
        $this->setEnvVars([self::OPTIMIZATION_FLAG => $optimized ? '1' : 'false']);

        if ($finder === null) {
            $finder = static::createStub(TemplateFinder::class);
            $finder->method('find')->willReturnArgument(0);
        }

        $twig = new TwigEnvironment($loader, ['cache' => false]);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);

        $twig->addExtension(new NodeExtension($finder, $scopeDetector));
        $twig->addExtension(new IconCacheTwigFilter());
        $twig->addExtension(new IconExtension($finder));

        return $twig;
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function buildTemplates(array $overrides = []): array
    {
        $templates = [
            self::ICON_TEMPLATE_NAME => self::ICON_TEMPLATE,
            '@Storefront/assets/icon/default/star.svg' => self::STAR_DEFAULT_SVG,
            '@Storefront/assets/icon/solid/star.svg' => self::STAR_SOLID_SVG,
            '@Storefront/assets/icon/default/plain.svg' => self::PLAIN_SVG,
            '@CustomPlugin/assets/icon/default/logo.svg' => self::CUSTOM_NAMESPACE_SVG,
            '@CustomPlugin/assets/icon/default/star.svg' => self::CUSTOM_NAMESPACE_SVG,
            '@CustomTheme/theme-icons/star.svg' => self::THEME_OVERRIDE_SVG,
        ];

        $counter = ++self::$templateCounter;
        foreach ($overrides as $name => $content) {
            $templates[$name] = $content . (\str_ends_with($name, '.twig') ? \sprintf('{# %d #}', $counter) : '');
        }

        return $templates;
    }
}
