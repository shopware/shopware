<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\Extension\EscaperExtension;
use Twig\Extension\GlobalsInterface;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\LoaderInterface;
use Twig\Node\Node;
use Twig\Runtime\EscaperRuntime;
use Twig\Sandbox\SecurityPolicy;
use Twig\Source;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigEnvironment::class)]
class TwigEnvironmentTest extends TestCase
{
    public function testTemplateClassCacheHitsSkipExtensionChecks(): void
    {
        $environment = $this->getMockBuilder(TwigEnvironment::class)
            ->setConstructorArgs([new ArrayLoader(['item.twig' => 'item']), ['auto_reload' => false]])
            ->onlyMethods(['hasExtension'])
            ->getMock();
        $environment->method('hasExtension')->willReturnMap([
            [SandboxExtension::class, false],
            [EscaperExtension::class, true],
        ]);
        $first = $environment->getTemplateClass('item.twig');
        $environment->expects($this->never())->method('hasExtension');

        static::assertSame($first, $environment->getTemplateClass('item.twig'));
        static::assertSame($first, $environment->getTemplateClass('item.twig'));
    }

    public function testAddingSandboxAfterCachingBypassesTemplateClassCache(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->exactly(3))->method('getCacheKey')->willReturn('item');
        $environment = new TwigEnvironment($loader, ['auto_reload' => false]);
        $environment->getTemplateClass('item.twig');
        $environment->getTemplateClass('item.twig');

        $environment->addExtension(new SandboxExtension(new SecurityPolicy()));

        $environment->getTemplateClass('item.twig');
        $environment->getTemplateClass('item.twig');
    }

    public function testSettingExtensionsRefreshesSandboxDetection(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->exactly(3))->method('getCacheKey')->willReturn('item');
        $environment = new TwigEnvironment($loader, ['auto_reload' => false]);
        $environment->getTemplateClass('item.twig');
        $environment->getTemplateClass('item.twig');

        $environment->setExtensions([new SandboxExtension(new SecurityPolicy())]);

        $environment->getTemplateClass('item.twig');
        $environment->getTemplateClass('item.twig');
    }

    public function testCachesTemplateClassLookupUntilReset(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->exactly(2))->method('getCacheKey')->with('item.html.twig')->willReturn('item-cache-key');
        $environment = new TwigEnvironment($loader, ['auto_reload' => false]);

        $class = $environment->getTemplateClass('item.html.twig');
        static::assertSame($class, $environment->getTemplateClass('item.html.twig'));
        $environment->reset();
        static::assertSame($class, $environment->getTemplateClass('item.html.twig'));
    }

    public function testAutoReloadKeepsCheckingLoaderCacheKeys(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->exactly(2))->method('getCacheKey')->with('item.html.twig')->willReturnOnConsecutiveCalls('first', 'second');
        $environment = new TwigEnvironment($loader, ['auto_reload' => true]);

        static::assertNotSame($environment->getTemplateClass('item.html.twig'), $environment->getTemplateClass('item.html.twig'));
    }

    public function testTemplateClassesTrackTemplateScopesAfterReplacingLoader(): void
    {
        $hierarchyBuilder = static::createStub(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->method('buildHierarchy')->willReturn(['Storefront' => 0]);
        $request = new Request();
        $requests = new RequestStack();
        $requests->push($request);
        $scopeDetector = new TemplateScopeDetector($requests);
        $hierarchy = new CurrentNamespaceHierarchy($hierarchyBuilder, $scopeDetector);
        $environment = new TwigEnvironment(new ArrayLoader(['item.twig' => 'item']), ['auto_reload' => false]);
        $environment->getTemplateClass('item.twig');
        $environment->setLoader(new HierarchyAwareLoader(new ArrayLoader(['item.twig' => 'item']), $hierarchy));
        $first = $environment->getTemplateClass('item.twig');

        $request->attributes->set(TemplateScopeDetector::SCOPES_ATTRIBUTE, ['document']);
        static::assertNotSame($first, $environment->getTemplateClass('item.twig'));
        $request->attributes->set(TemplateScopeDetector::SCOPES_ATTRIBUTE, ['default']);
        static::assertSame($first, $environment->getTemplateClass('item.twig'));
    }

    public function testSandboxKeepsTwigTemplateClassChecks(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->exactly(2))->method('getCacheKey')->with('item.html.twig')->willReturnOnConsecutiveCalls('first', 'second');
        $environment = new TwigEnvironment($loader, ['auto_reload' => false]);
        $environment->addExtension(new SandboxExtension(new SecurityPolicy()));

        static::assertNotSame($environment->getTemplateClass('item.html.twig'), $environment->getTemplateClass('item.html.twig'));
    }

    public function testReenablingCachingDoesNotReuseClassesFromBeforeAutoReload(): void
    {
        $loader = new ArrayLoader(['item.html.twig' => 'first']);
        $environment = new TwigEnvironment($loader, ['auto_reload' => false]);
        $first = $environment->getTemplateClass('item.html.twig');
        $environment->enableAutoReload();
        $loader->setTemplate('item.html.twig', 'second');
        $second = $environment->getTemplateClass('item.html.twig');
        $environment->disableAutoReload();

        static::assertNotSame($first, $second);
        static::assertSame($second, $environment->getTemplateClass('item.html.twig'));
    }

    public function testAutoReloadToggleInvalidatesClassesWithoutAnIntermediateLookup(): void
    {
        $loader = new ArrayLoader(['item.twig' => 'first']);
        $environment = new TwigEnvironment($loader, ['auto_reload' => false]);
        $first = $environment->getTemplateClass('item.twig');

        $environment->enableAutoReload();
        $loader->setTemplate('item.twig', 'second');
        $environment->disableAutoReload();

        static::assertNotSame($first, $environment->getTemplateClass('item.twig'));
    }

    public function testPartiallyFailedExtensionSetupStillUpdatesSandboxDetection(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->exactly(3))->method('getCacheKey')->willReturn('item');
        $environment = new TwigEnvironment($loader, ['auto_reload' => false]);
        $environment->getTemplateClass('item.twig');

        $exception = null;
        try {
            $environment->setExtensions([new SandboxExtension(new SecurityPolicy()), new CoreExtension()]);
        } catch (\LogicException $exception) {
        }

        static::assertInstanceOf(\LogicException::class, $exception);
        $environment->getTemplateClass('item.twig');
        $environment->getTemplateClass('item.twig');
    }

    public function testIncludesAndBlockOverridesRenderIdenticallyAfterReset(): void
    {
        $loader = new ArrayLoader([
            'base.html.twig' => '<nav>{% block navigation %}base{% endblock %}</nav>',
            'theme.html.twig' => '{% extends "base.html.twig" %}{% block navigation %}{% for label in labels %}{% include "item.html.twig" %}{% endfor %}{% endblock %}',
            'item.html.twig' => '<a>{{ label }}</a>',
        ]);
        $environment = new TwigEnvironment($loader, ['auto_reload' => false]);

        static::assertSame('<nav><a>&lt;one&gt;</a><a>two</a></nav>', $environment->render('theme.html.twig', ['labels' => ['<one>', 'two']]));

        $loader->setTemplate('item.html.twig', '<span>{{ label }}</span>');
        $environment->reset();

        static::assertSame('<nav><span>&lt;one&gt;</span><span>two</span></nav>', $environment->render('theme.html.twig', ['labels' => ['<one>', 'two']]));
    }

    public function testReplacingLoaderInvalidatesTemplateClasses(): void
    {
        $environment = new TwigEnvironment(new ArrayLoader(['item.html.twig' => 'first']), ['auto_reload' => false]);
        $first = $environment->getTemplateClass('item.html.twig');
        $environment->setLoader(new ArrayLoader(['item.html.twig' => 'second']));

        static::assertNotSame($first, $environment->getTemplateClass('item.html.twig'));
    }

    public function testRemovingTemplateCacheInvalidatesTemplateClass(): void
    {
        $environment = new TwigEnvironment(new ArrayLoader(['item.html.twig' => 'item']), ['auto_reload' => false]);
        $first = $environment->getTemplateClass('item.html.twig');
        $environment->removeCache('item.html.twig');

        static::assertNotSame($first, $environment->getTemplateClass('item.html.twig'));
    }

    public function testTemplateClassesTrackDebugAndStrictVariableOptions(): void
    {
        $environment = new TwigEnvironment(new ArrayLoader(['item.html.twig' => 'item']), ['auto_reload' => false]);
        $first = $environment->getTemplateClass('item.html.twig');
        $environment->enableDebug();
        static::assertNotSame($first, $environment->getTemplateClass('item.html.twig'));
        $environment->disableDebug();
        static::assertSame($first, $environment->getTemplateClass('item.html.twig'));
        $environment->enableStrictVariables();
        static::assertNotSame($first, $environment->getTemplateClass('item.html.twig'));
        $environment->disableStrictVariables();
        static::assertSame($first, $environment->getTemplateClass('item.html.twig'));
    }

    public function testTemplateClassesTrackEscapingStrategyAndEmbeddedIndex(): void
    {
        $environment = new TwigEnvironment(new ArrayLoader(['item.html.twig' => 'item']), ['auto_reload' => false]);
        $first = $environment->getTemplateClass('item.html.twig');
        $environment->getExtension(EscaperExtension::class)->setDefaultStrategy('js');
        static::assertNotSame($first, $environment->getTemplateClass('item.html.twig'));
        static::assertNotSame($environment->getTemplateClass('item.html.twig'), $environment->getTemplateClass('item.html.twig', 0));
    }

    public function testAddingAnExtensionInvalidatesTemplateClasses(): void
    {
        $environment = new TwigEnvironment(new ArrayLoader(['item.html.twig' => 'item']), ['auto_reload' => false]);
        $first = $environment->getTemplateClass('item.html.twig');
        $environment->addExtension(new class extends AbstractExtension {});

        static::assertNotSame($first, $environment->getTemplateClass('item.html.twig'));
    }

    public function testUsesShopwareGetAttributeFunctionAndCachedEscaperRuntime(): void
    {
        $code = (new TwigEnvironment(new ArrayLoader(['bla' => '{{ test.bla }}'])))
            ->compileSource(new Source('{{ test.bla }}', 'bla'));

        static::assertStringContainsString('\Shopware\Core\Framework\Adapter\Twig\SwTwigFunction::getAttribute', $code);
        // Twig 3.29 fetches the escaper runtime per call, 3.30 keeps it in a template property: both shapes are rewritten
        static::assertStringContainsString('\Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime::escape(', $code);
        static::assertStringNotContainsString('$this->env->getRuntime(\'Twig\\Runtime\\EscaperRuntime\')->escape(', $code);
        static::assertStringNotContainsString('$this->escaper->escape(', $code);
    }

    /**
     * The installed Twig decides which shape {@see testUsesShopwareGetAttributeFunctionAndCachedEscaperRuntime} sees,
     * so this feeds both shapes through the rewrite directly: the per-call runtime lookup Twig compiled up to 3.29
     * and the `$escaper` template property it compiles since 3.30, nested the way an autoescaped filter call is.
     */
    public function testRewritesBothEscapeCallShapesTwigCompiles(): void
    {
        $compiled = new #[YieldReady] class extends Node {
            public function compile(Compiler $compiler): void
            {
                $compiler->raw("\$this->env->getRuntime('Twig\\Runtime\\EscaperRuntime')->escape((\$context['value'] ?? null), 'html', null, true);\n");
                $compiler->raw("\$this->escaper->escape(\$this->escaper->escape((\$context['value'] ?? null), 'js'), 'html', null, true);\n");
            }
        };

        $code = (new TwigEnvironment(new ArrayLoader()))->compile($compiled);

        static::assertSame(
            "\\Shopware\\Core\\Framework\\Adapter\\Twig\\Runtime\\CachedEscaperRuntime::escape(\$this->env->getRuntime('Twig\\Runtime\\EscaperRuntime'), (\$context['value'] ?? null), 'html', null, true);\n"
            . "\\Shopware\\Core\\Framework\\Adapter\\Twig\\Runtime\\CachedEscaperRuntime::escape(\$this->escaper, \\Shopware\\Core\\Framework\\Adapter\\Twig\\Runtime\\CachedEscaperRuntime::escape(\$this->escaper, (\$context['value'] ?? null), 'js'), 'html', null, true);\n",
            $code,
        );
    }

    public function testRenderedTemplatesEscapeThroughTheCache(): void
    {
        CachedEscaperRuntime::resetEscapeCache();

        try {
            $twig = new TwigEnvironment(new ArrayLoader(['bla' => '{{ value|escape(\'counted\') }}']));
            $callCount = 0;
            $twig->getRuntime(EscaperRuntime::class)->setEscaper('counted', static function (string $string) use (&$callCount): string {
                ++$callCount;

                return 'escaped:' . $string;
            });

            static::assertSame('escaped:foo', $twig->render('bla', ['value' => 'foo']));
            static::assertSame('escaped:foo', $twig->render('bla', ['value' => 'foo']));
            // the second render is served from the escape cache, the escaper itself ran once
            static::assertSame(1, $callCount);
        } finally {
            CachedEscaperRuntime::resetEscapeCache();
        }
    }

    public function testResetClearsCachedEscaperRuntimeCache(): void
    {
        CachedEscaperRuntime::resetEscapeCache();

        try {
            $callCount = 0;
            $originalEscaperRuntime = new EscaperRuntime();
            $originalEscaperRuntime->setEscaper('test', static function (string $string) use (&$callCount): string {
                ++$callCount;

                return $string;
            });

            CachedEscaperRuntime::escape($originalEscaperRuntime, 'foo', 'test');
            CachedEscaperRuntime::escape($originalEscaperRuntime, 'foo', 'test');

            (new TwigEnvironment(new ArrayLoader()))->reset();

            CachedEscaperRuntime::escape($originalEscaperRuntime, 'foo', 'test');
            CachedEscaperRuntime::escape($originalEscaperRuntime, 'foo', 'test');

            static::assertSame(2, $callCount, 'The inner runtime should be called once before and once after the reset');
        } finally {
            CachedEscaperRuntime::resetEscapeCache();
        }
    }

    public function testResetMakesTheNextRenderResolveTheGlobalsAgain(): void
    {
        $extension = new class extends AbstractExtension implements GlobalsInterface {
            public string $value = 'first request';

            public function getGlobals(): array
            {
                return ['requestValue' => $this->value];
            }
        };

        $environment = new TwigEnvironment(new ArrayLoader(['test' => '{{ requestValue }}']));
        $environment->addExtension($extension);

        static::assertSame('first request', $environment->render('test'));

        $extension->value = 'second request';
        static::assertSame('first request', $environment->render('test'), 'Twig serves the globals it resolved on the first render');

        $environment->reset();

        static::assertSame('second request', $environment->render('test'));
    }

    public function testMarkupEscapeIsWorkingCorrectly(): void
    {
        $template = <<<'TWIG'
{% for name in names %}
    {% set captured %}{{ name }}{% endset %}
    Hello {{ captured|trim|e }}
{% endfor %}
TWIG;

        $names = [
            'John Doe',
            'Jane Doe',
            'Peter Doe',
            'Hans Doe',
            'Harald Doe',
            'Will Doe',
        ];
        $renderedTemplate = (new TwigEnvironment(new ArrayLoader(['test' => $template])))
            ->render('test', ['names' => $names]);

        foreach ($names as $name) {
            static::assertStringContainsString('Hello ' . $name, $renderedTemplate);
        }
    }

    public function testRenderWithTimezoneOverridePassesThroughNullTimezoneWithoutMutation(): void
    {
        $twig = $this->createTimezoneTestTwig();

        static::assertSame('2026-01-01', $twig->renderWithTimezoneOverride('test', [
            'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
        ]));
        static::assertSame('UTC', $this->getCoreExtension($twig)->getTimezone()->getName());
    }

    public function testRenderWithTimezoneOverridePassesThroughEmptyTimezoneWithoutMutation(): void
    {
        $twig = $this->createTimezoneTestTwig();

        static::assertSame('2026-01-01', $twig->renderWithTimezoneOverride('test', [
            'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
        ], ''));
        static::assertSame('UTC', $this->getCoreExtension($twig)->getTimezone()->getName());
    }

    public function testRenderWithTimezoneOverrideAppliesStringTimezoneAndRestoresAfterwards(): void
    {
        $twig = $this->createTimezoneTestTwig();

        static::assertSame('2026-01-02', $twig->renderWithTimezoneOverride('test', [
            'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
        ], 'Europe/Berlin'));
        static::assertSame('UTC', $this->getCoreExtension($twig)->getTimezone()->getName());
    }

    public function testRenderWithTimezoneOverrideAppliesDateTimeZoneObjectAndRestoresAfterwards(): void
    {
        $twig = $this->createTimezoneTestTwig();

        static::assertSame('2026-01-02', $twig->renderWithTimezoneOverride('test', [
            'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
        ], new \DateTimeZone('Europe/Berlin')));
        static::assertSame('UTC', $this->getCoreExtension($twig)->getTimezone()->getName());
    }

    public function testRenderWithTimezoneOverrideRestoresTimezoneWhenRenderThrows(): void
    {
        $exception = new \RuntimeException('boom');
        $twig = $this->getMockBuilder(TwigEnvironment::class)
            ->setConstructorArgs([new ArrayLoader(['test' => ''])])
            ->onlyMethods(['render'])
            ->getMock();
        $twig->expects($this->once())->method('render')->willThrowException($exception);
        $this->getCoreExtension($twig)->setTimezone('UTC');

        static::expectExceptionObject($exception);

        try {
            $twig->renderWithTimezoneOverride('test', [], 'Europe/Berlin');
        } finally {
            static::assertSame('UTC', $this->getCoreExtension($twig)->getTimezone()->getName());
        }
    }

    public function testRenderWithTimezoneOverrideFallsBackToConfiguredTimezoneInV680(): void
    {
        $twig = $this->createTimezoneTestTwig();
        $this->getCoreExtension($twig)->setTimezone('Europe/Berlin');
        $twig->overrideTimezone('America/New_York');

        static::assertSame('America/New_York', $this->getCoreExtension($twig)->getTimezone()->getName());

        Feature::fake(['v6.8.0.0'], function () use ($twig): void {
            static::assertSame('2026-01-02', $twig->renderWithTimezoneOverride('test', [
                'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
            ]));
            static::assertSame('America/New_York', $this->getCoreExtension($twig)->getTimezone()->getName());
        });
    }

    public function testRenderWithTimezoneOverridePrefersExplicitTimezoneOverConfiguredInV680(): void
    {
        $twig = $this->createTimezoneTestTwig();
        $twig->overrideTimezone('America/New_York');

        Feature::fake(['v6.8.0.0'], function () use ($twig): void {
            static::assertSame('2026-01-02', $twig->renderWithTimezoneOverride('test', [
                'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
            ], 'Europe/Berlin'));
        });
    }

    public function testRenderWithTimezoneOverrideWithoutPriorOverrideRendersUnchangedInV680(): void
    {
        $twig = $this->createTimezoneTestTwig();

        Feature::fake(['v6.8.0.0'], function () use ($twig): void {
            static::assertSame('2026-01-01', $twig->renderWithTimezoneOverride('test', [
                'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
            ]));
            static::assertSame('UTC', $this->getCoreExtension($twig)->getTimezone()->getName());
        });
    }

    public function testRenderWithTimezoneOverrideIgnoresConfiguredTimezoneBeforeV680(): void
    {
        $twig = $this->createTimezoneTestTwig();
        $this->getCoreExtension($twig)->setTimezone('Europe/Berlin');
        $twig->overrideTimezone('UTC');

        Feature::fake([], function () use ($twig): void {
            static::assertSame('2026-01-01', $twig->renderWithTimezoneOverride('test', [
                'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
            ]));
        });
    }

    public function testOverrideTimezoneKeepsFirstConfiguredValue(): void
    {
        $twig = $this->createTimezoneTestTwig();
        $this->getCoreExtension($twig)->setTimezone('Europe/Berlin');
        $twig->overrideTimezone('America/New_York');
        $twig->overrideTimezone('UTC');

        static::assertSame('UTC', $this->getCoreExtension($twig)->getTimezone()->getName());

        Feature::fake(['v6.8.0.0'], function () use ($twig): void {
            static::assertSame('2026-01-02', $twig->renderWithTimezoneOverride('test', [
                'testDate' => new \DateTimeImmutable('2026-01-01 23:30:00', new \DateTimeZone('UTC')),
            ]));
        });
    }

    public function testOverrideTimezoneWithoutCoreExtensionDoesNothing(): void
    {
        $twig = $this->getMockBuilder(TwigEnvironment::class)
            ->setConstructorArgs([new ArrayLoader()])
            ->onlyMethods(['hasExtension'])
            ->getMock();
        $twig->expects($this->atLeastOnce())->method('hasExtension')->willReturn(false);
        $this->getCoreExtension($twig)->setTimezone('UTC');

        $twig->overrideTimezone('Europe/Berlin');

        static::assertSame('UTC', $this->getCoreExtension($twig)->getTimezone()->getName());
    }

    private function createTimezoneTestTwig(): TwigEnvironment
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{{ testDate|date("Y-m-d") }}',
        ]));
        $this->getCoreExtension($twig)->setTimezone('UTC');

        return $twig;
    }

    private function getCoreExtension(TwigEnvironment $twig): CoreExtension
    {
        return $twig->getExtension(CoreExtension::class);
    }
}
