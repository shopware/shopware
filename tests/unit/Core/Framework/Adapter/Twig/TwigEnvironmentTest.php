<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Twig\Attribute\YieldReady;
use Twig\Cache\CacheInterface;
use Twig\Cache\RemovableCacheInterface;
use Twig\Compiler;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\Extension\EscaperExtension;
use Twig\Extension\GlobalsInterface;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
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

    public function testGetTemplateClassMatchesParentForPlainAndIndexedTemplates(): void
    {
        $loader = new ArrayLoader(['test.html.twig' => 'hello']);
        $twig = new TwigEnvironment($loader);
        $stock = new Environment($loader, ['use_yield' => true]);

        $first = $twig->getTemplateClass('test.html.twig');
        static::assertSame($stock->getTemplateClass('test.html.twig'), $first);
        static::assertSame($first, $twig->getTemplateClass('test.html.twig'));
        static::assertSame($stock->getTemplateClass('test.html.twig', 2), $twig->getTemplateClass('test.html.twig', 2));
    }

    public function testGetTemplateClassServesRepeatedLookupsFromCache(): void
    {
        $twig = new class(new ArrayLoader(['test.html.twig' => 'hello'])) extends TwigEnvironment {
            public int $hasExtensionCalls = 0;

            public function hasExtension(string $class): bool
            {
                ++$this->hasExtensionCalls;

                return parent::hasExtension($class);
            }
        };

        $first = $twig->getTemplateClass('test.html.twig');
        $callsAfterFirst = $twig->hasExtensionCalls;

        static::assertSame($first, $twig->getTemplateClass('test.html.twig'));
        static::assertSame($first . '___1', $twig->getTemplateClass('test.html.twig', 1));
        static::assertSame($callsAfterFirst, $twig->hasExtensionCalls, 'Cached lookups must not re-run parent::getTemplateClass()');

        $twig->enableDebug();
        $afterDebug = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($first, $afterDebug);
        static::assertGreaterThan($callsAfterFirst, $twig->hasExtensionCalls, 'enableDebug() must invalidate the template class cache');

        $callsAfterDebug = $twig->hasExtensionCalls;
        static::assertSame($afterDebug, $twig->getTemplateClass('test.html.twig'));
        static::assertSame($callsAfterDebug, $twig->hasExtensionCalls, 'Lookup after invalidation should be served from cache again');
    }

    public function testGetTemplateClassRecomputesWhenLoaderCacheKeyChanges(): void
    {
        $loader = new ArrayLoader(['test.html.twig' => 'v1']);
        $twig = new TwigEnvironment($loader);
        $stock = new Environment($loader, ['use_yield' => true]);

        $first = $twig->getTemplateClass('test.html.twig');
        $loader->setTemplate('test.html.twig', 'v2');

        $second = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($first, $second);
        static::assertSame($stock->getTemplateClass('test.html.twig'), $second);
    }

    public function testGetTemplateClassRecomputesWhenAutoescapeStrategyChanges(): void
    {
        $loader = new ArrayLoader(['test.html.twig' => 'hello']);
        $twig = new TwigEnvironment($loader);
        $stock = new Environment($loader, ['use_yield' => true]);

        $htmlClass = $twig->getTemplateClass('test.html.twig');
        static::assertSame($stock->getTemplateClass('test.html.twig'), $htmlClass);

        $twig->getExtension(EscaperExtension::class)->setDefaultStrategy(false);
        $stock->getExtension(EscaperExtension::class)->setDefaultStrategy(false);
        $noEscapeClass = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($htmlClass, $noEscapeClass);
        static::assertSame($stock->getTemplateClass('test.html.twig'), $noEscapeClass);
        static::assertSame($noEscapeClass, $twig->getTemplateClass('test.html.twig'));

        $twig->getExtension(EscaperExtension::class)->setDefaultStrategy('js');
        $stock->getExtension(EscaperExtension::class)->setDefaultStrategy('js');
        $jsClass = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($htmlClass, $jsClass);
        static::assertNotSame($noEscapeClass, $jsClass);
        static::assertSame($stock->getTemplateClass('test.html.twig'), $jsClass);
    }

    public function testGetTemplateClassRecomputesWhenDebugOrStrictVariablesToggle(): void
    {
        $loader = new ArrayLoader(['test.html.twig' => 'hello']);
        $twig = new TwigEnvironment($loader);
        $stock = new Environment($loader, ['use_yield' => true]);

        $base = $twig->getTemplateClass('test.html.twig');

        $twig->enableDebug();
        $stock->enableDebug();
        $debug = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($base, $debug);
        static::assertSame($stock->getTemplateClass('test.html.twig'), $debug);

        $twig->disableDebug();
        $stock->disableDebug();
        static::assertSame($base, $twig->getTemplateClass('test.html.twig'));

        $twig->enableStrictVariables();
        $stock->enableStrictVariables();
        $strict = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($base, $strict);
        static::assertSame($stock->getTemplateClass('test.html.twig'), $strict);

        $twig->disableStrictVariables();
        $stock->disableStrictVariables();
        static::assertSame($base, $twig->getTemplateClass('test.html.twig'));
    }

    public function testGetTemplateClassRecomputesWhenExtensionsChange(): void
    {
        $loader = new ArrayLoader(['test.html.twig' => 'hello']);
        $twig = new TwigEnvironment($loader);
        $stock = new Environment($loader, ['use_yield' => true]);
        $extraA = new class extends AbstractExtension {};
        $extraB = new class extends AbstractExtension {};

        $base = $twig->getTemplateClass('test.html.twig');

        $twig->addExtension($extraA);
        $stock->addExtension($extraA);
        $afterAdd = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($base, $afterAdd);
        static::assertSame($stock->getTemplateClass('test.html.twig'), $afterAdd);

        $twig->setExtensions([$extraB]);
        $stock->setExtensions([$extraB]);
        $afterSet = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($afterAdd, $afterSet);
        static::assertSame($stock->getTemplateClass('test.html.twig'), $afterSet);
    }

    public function testGetTemplateClassMatchesParentWhenSandboxExtensionIsRegistered(): void
    {
        $loader = new ArrayLoader(['test.html.twig' => 'hello']);
        $twig = new TwigEnvironment($loader);
        $stock = new Environment($loader, ['use_yield' => true]);

        $withoutSandbox = $twig->getTemplateClass('test.html.twig');

        $twig->addExtension(new SandboxExtension(new SecurityPolicy(['if'])));
        $stock->addExtension(new SandboxExtension(new SecurityPolicy(['if'])));

        $withSandbox = $twig->getTemplateClass('test.html.twig');
        static::assertNotSame($withoutSandbox, $withSandbox);
        static::assertSame($stock->getTemplateClass('test.html.twig'), $withSandbox);
        static::assertSame($stock->getTemplateClass('test.html.twig', 1), $twig->getTemplateClass('test.html.twig', 1));
    }

    public function testGetTemplateClassReflectsRemoveCacheAcrossReset(): void
    {
        $cache = new class implements CacheInterface, RemovableCacheInterface {
            public function generateKey(string $name, string $className): string
            {
                return '';
            }

            public function write(string $key, string $content): void
            {
            }

            public function load(string $key): void
            {
            }

            public function getTimestamp(string $key): int
            {
                return 0;
            }

            public function remove(string $name, string $className): void
            {
            }
        };
        $twig = new TwigEnvironment(new ArrayLoader(['test.html.twig' => 'hello']), ['cache' => $cache]);

        $before = $twig->getTemplateClass('test.html.twig');
        $twig->removeCache('test.html.twig');
        $after = $twig->getTemplateClass('test.html.twig');

        static::assertNotSame($before, $after);

        $twig->reset();

        static::assertSame($after, $twig->getTemplateClass('test.html.twig'));
    }

    public function testGetTemplateClassReflectsRemoveCacheEvenWhenCacheRejectsRemoval(): void
    {
        $nonRemovableCache = new class implements CacheInterface {
            public function generateKey(string $name, string $className): string
            {
                return '';
            }

            public function write(string $key, string $content): void
            {
            }

            public function load(string $key): void
            {
            }

            public function getTimestamp(string $key): int
            {
                return 0;
            }
        };
        $twig = new TwigEnvironment(new ArrayLoader(['test.html.twig' => 'hello']), ['cache' => $nonRemovableCache]);

        $before = $twig->getTemplateClass('test.html.twig');

        try {
            $twig->removeCache('test.html.twig');
            static::fail('Expected removeCache() to throw for a non-removable cache.');
        } catch (\LogicException) {
            // Twig mutates hotCache before throwing for non-removable caches
        }

        static::assertNotSame($before, $twig->getTemplateClass('test.html.twig'));
    }

    public function testGetTemplateClassSkipsLongLoaderKeysAndBoundsCacheSize(): void
    {
        $templates = ['long.html.twig' => str_repeat('a', 300)];
        for ($i = 0; $i < 1001; ++$i) {
            $templates['t' . $i] = (string) $i;
        }
        $loader = new ArrayLoader($templates);
        $twig = new TwigEnvironment($loader);
        $stock = new Environment($loader, ['use_yield' => true]);

        static::assertSame($stock->getTemplateClass('long.html.twig'), $twig->getTemplateClass('long.html.twig'));

        for ($i = 0; $i < 1001; ++$i) {
            $name = 't' . $i;
            static::assertSame($stock->getTemplateClass($name), $twig->getTemplateClass($name));
        }

        static::assertSame($stock->getTemplateClass('t0'), $twig->getTemplateClass('t0'));
    }

    public function testGetTemplateClassFallsBackForInvalidAutoescapeStrategy(): void
    {
        $loader = new ArrayLoader(['test.html.twig' => 'hello']);
        $twig = new TwigEnvironment($loader);
        $stock = new Environment($loader, ['use_yield' => true]);
        $strategy = static fn (string $name): mixed => null;

        // @phpstan-ignore argument.type (proves fallback when a custom callback returns an unexpected strategy)
        $twig->getExtension(EscaperExtension::class)->setDefaultStrategy($strategy);
        // @phpstan-ignore argument.type (mirrors the TwigEnvironment setup above for stock comparison)
        $stock->getExtension(EscaperExtension::class)->setDefaultStrategy($strategy);

        static::assertSame($stock->getTemplateClass('test.html.twig'), $twig->getTemplateClass('test.html.twig'));
    }

    public function testGetTemplateClassWorksWithoutEscaperExtension(): void
    {
        $twig = new class(new ArrayLoader(['test.html.twig' => 'hello'])) extends TwigEnvironment {
            public function hasExtension(string $class): bool
            {
                return false;
            }
        };

        $first = $twig->getTemplateClass('test.html.twig');
        static::assertSame($first, $twig->getTemplateClass('test.html.twig'));
        static::assertSame($first . '___1', $twig->getTemplateClass('test.html.twig', 1));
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
