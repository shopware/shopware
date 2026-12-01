<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\Extension\GlobalsInterface;
use Twig\Loader\ArrayLoader;
use Twig\Node\Node;
use Twig\Runtime\EscaperRuntime;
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

    public function testTemplateClassMatchesTwigWithoutSuffixResolver(): void
    {
        $loader = new ArrayLoader(['test' => 'test']);

        static::assertSame(
            (new Environment($loader, ['use_yield' => true]))->getTemplateClass('test', 2),
            (new TwigEnvironment($loader))->getTemplateClass('test', 2),
        );
    }

    public function testSuffixResolverIsAppendedBeforeTheEmbeddedTemplateIndex(): void
    {
        $environment = new TwigEnvironment(new ArrayLoader(['test' => 'test']));
        $templateClass = $environment->getTemplateClass('test');

        $environment->setTemplateClassSuffixResolver(static fn (): string => 'suffix');

        static::assertSame($templateClass . '_suffix', $environment->getTemplateClass('test'));
        static::assertSame($templateClass . '_suffix___2', $environment->getTemplateClass('test', 2));
    }

    public function testRendersEmbeddedTemplatesWithSuffixResolver(): void
    {
        $environment = new TwigEnvironment(new ArrayLoader([
            'page' => '{% embed "frame" %}{% block content %}embedded with suffix{% endblock %}{% endembed %}',
            'frame' => '[{% block content %}{% endblock %}]',
        ]));
        $environment->setTemplateClassSuffixResolver(static fn (): string => 'suffix');

        static::assertSame('[embedded with suffix]', $environment->render('page'));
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
