<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\File;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\TemplateNamespaceHierarchyBuilderInterface;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\File\Discovery\SalesChannelFile;
use Shopware\Core\System\SalesChannel\File\Event\SalesChannelFileTemplateResolveEvent;
use Shopware\Core\System\SalesChannel\File\SalesChannelFileTemplateResolver;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SalesChannelFileTemplateResolver::class)]
class SalesChannelFileTemplateResolverTest extends TestCase
{
    public function testItUsesExtensionOwnedBaseTemplateFromResolvedChain(): void
    {
        $resolver = $this->createResolver([
            '@VendorBase/files/agentic/llms.txt.twig' => '{% block content %}vendor base{% endblock %}',
            '@Ucp/files/agentic/llms.txt.twig' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}ucp + {{ parent() }}{% endblock %}',
        ], ['Ucp' => 0, 'VendorBase' => -1, 'Framework' => -2]);

        $file = $this->createSalesChannelFile([
            'Ucp' => '@Ucp/files/agentic/llms.txt.twig',
            'VendorBase' => '@VendorBase/files/agentic/llms.txt.twig',
        ]);

        static::assertSame('@VendorBase/files/agentic/llms.txt.twig', $resolver->getBaseTemplateName($file));
        static::assertSame('@Ucp/files/agentic/llms.txt.twig', $resolver->getRenderTemplateName($file));
    }

    public function testItUsesResolvedChainInsteadOfParsingTemplateSource(): void
    {
        $resolver = $this->createResolver([
            '@Framework/files/agentic/llms.txt.twig' => '{# {% extends "ignored.html.twig" %} #}{% set example = "{% sw_extends ignored %}" %}{% block content %}core{% endblock %}',
            '@Ucp/files/agentic/llms.txt.twig' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}ucp + {{ parent() }}{% endblock %}',
        ], ['Ucp' => 0, 'Framework' => -1]);

        $file = $this->createSalesChannelFile([
            'Ucp' => '@Ucp/files/agentic/llms.txt.twig',
            'Framework' => '@Framework/files/agentic/llms.txt.twig',
        ]);

        static::assertSame('@Framework/files/agentic/llms.txt.twig', $resolver->getBaseTemplateName($file));
        static::assertSame('@Ucp/files/agentic/llms.txt.twig', $resolver->getRenderTemplateName($file));
    }

    public function testItResolvesTemplateChainForSalesChannelContext(): void
    {
        $hierarchyBuilder = new SalesChannelFileTemplateResolverTestMutableHierarchyBuilder(['Framework' => 0]);
        $dispatcher = new EventDispatcher();
        $salesChannelId = 'sales-channel-id';
        $dispatcher->addListener(SalesChannelFileTemplateResolveEvent::class, static function (SalesChannelFileTemplateResolveEvent $event) use ($hierarchyBuilder, $salesChannelId): void {
            static::assertSame($salesChannelId, $event->salesChannelId);

            $hierarchyBuilder->setHierarchy(['Ucp' => 0, 'Framework' => -1]);
        });

        $resolver = $this->createResolverWithHierarchyBuilder([
            '@Framework/files/agentic/llms.txt.twig' => '{% block content %}core{% endblock %}',
            '@Ucp/files/agentic/llms.txt.twig' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}ucp + {{ parent() }}{% endblock %}',
        ], $hierarchyBuilder, $dispatcher);

        $file = $this->createSalesChannelFile([]);

        static::assertSame('@Framework/files/agentic/llms.txt.twig', $resolver->getBaseTemplateName($file));
        static::assertSame('@Ucp/files/agentic/llms.txt.twig', $resolver->getRenderTemplateName($file, $salesChannelId));
    }

    public function testItResolvesCaseVariantsAsOneTemplateChain(): void
    {
        $resolver = $this->createResolver([
            '@Framework/files/agentic/AGENTS.md.twig' => '{% block content %}core{% endblock %}',
            '@Ucp/files/agentic/agents.md.twig' => '{% block content %}ucp{% endblock %}',
        ], ['Ucp' => 0, 'Framework' => -1]);

        $file = new SalesChannelFile(
            'agentic',
            'AGENTS.md',
            'files/agentic/AGENTS.md.twig',
            'text/markdown; charset=utf-8',
            'files/agentic/AGENTS.md.twig',
            [],
            [
                'files/agentic/AGENTS.md.twig',
                'files/agentic/agents.md.twig',
            ],
        );

        static::assertSame([
            'Ucp' => '@Ucp/files/agentic/agents.md.twig',
            'Framework' => '@Framework/files/agentic/AGENTS.md.twig',
        ], $resolver->resolveTemplateChain($file));
    }

    public function testCaseInsensitiveFileSystemResolvesEachNamespaceUnderTheSpellingItShips(): void
    {
        $resolver = $this->createResolverWithHierarchyBuilder(
            [],
            new SalesChannelFileTemplateResolverTestHierarchyBuilder(['Ucp' => 0, 'Framework' => -1]),
            loader: new SalesChannelFileTemplateResolverTestCaseInsensitiveLoader(__DIR__ . '/_fixtures/case-variants'),
        );

        $file = new SalesChannelFile(
            'agentic',
            'AGENTS.md',
            'files/agentic/AGENTS.md.twig',
            'text/markdown; charset=utf-8',
            'files/agentic/AGENTS.md.twig',
            [],
            [
                'files/agentic/AGENTS.md.twig',
                'files/agentic/agents.md.twig',
            ],
        );

        static::assertSame([
            'Ucp' => '@Ucp/files/agentic/agents.md.twig',
            'Framework' => '@Framework/files/agentic/AGENTS.md.twig',
        ], $resolver->resolveTemplateChain($file));
    }

    /**
     * @param array<string, string> $templates
     * @param array<string, int> $hierarchy
     */
    private function createResolver(array $templates, array $hierarchy): SalesChannelFileTemplateResolver
    {
        return $this->createResolverWithHierarchyBuilder(
            $templates,
            new SalesChannelFileTemplateResolverTestHierarchyBuilder($hierarchy),
            new EventDispatcher(),
        );
    }

    /**
     * @param array<string, string> $templates
     */
    private function createResolverWithHierarchyBuilder(
        array $templates,
        TemplateNamespaceHierarchyBuilderInterface $hierarchyBuilder,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?LoaderInterface $loader = null,
    ): SalesChannelFileTemplateResolver {
        $loader ??= new ArrayLoader($templates);
        $twig = new Environment($loader);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);

        return new SalesChannelFileTemplateResolver(
            new TemplateFinder(
                $twig,
                $loader,
                '',
                new CurrentNamespaceHierarchy(new NamespaceHierarchyBuilder([
                    $hierarchyBuilder,
                ]), $scopeDetector),
                $scopeDetector,
            ),
            new NamespaceHierarchyBuilder([
                $hierarchyBuilder,
            ]),
            $loader,
            $eventDispatcher ?? new EventDispatcher(),
        );
    }

    /**
     * @param array<string, string> $templates
     */
    private function createSalesChannelFile(array $templates): SalesChannelFile
    {
        return new SalesChannelFile(
            'agentic',
            'llms.txt',
            'files/agentic/llms.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/llms.txt.twig',
            $templates,
        );
    }
}

/**
 * @internal
 */
final readonly class SalesChannelFileTemplateResolverTestHierarchyBuilder implements TemplateNamespaceHierarchyBuilderInterface
{
    /**
     * @param array<string, int> $hierarchy
     */
    public function __construct(private array $hierarchy)
    {
    }

    public function buildNamespaceHierarchy(array $namespaceHierarchy): array
    {
        return $this->hierarchy + $namespaceHierarchy;
    }
}

/**
 * @internal
 */
final class SalesChannelFileTemplateResolverTestMutableHierarchyBuilder implements TemplateNamespaceHierarchyBuilderInterface
{
    /**
     * @param array<string, int> $hierarchy
     */
    public function __construct(private array $hierarchy)
    {
    }

    /**
     * @param array<string, int> $hierarchy
     */
    public function setHierarchy(array $hierarchy): void
    {
        $this->hierarchy = $hierarchy;
    }

    public function buildNamespaceHierarchy(array $namespaceHierarchy): array
    {
        return $this->hierarchy + $namespaceHierarchy;
    }
}

/**
 * @internal
 *
 * Behaves like Twig's filesystem loader on a case-insensitive file system: a template exists under any
 * spelling of its file name, and its path carries the requested spelling.
 */
final readonly class SalesChannelFileTemplateResolverTestCaseInsensitiveLoader implements LoaderInterface
{
    public function __construct(private string $directory)
    {
    }

    public function getSourceContext(string $name): Source
    {
        [$namespace, $fileName] = $this->split($name);

        return new Source('', $name, $this->directory . '/' . $namespace . '/' . $fileName);
    }

    public function getCacheKey(string $name): string
    {
        return mb_strtolower($name);
    }

    public function isFresh(string $name, int $time): bool
    {
        return true;
    }

    public function exists(string $name): bool
    {
        [$namespace, $fileName] = $this->split($name);
        $fileNames = is_dir($this->directory . '/' . $namespace) ? (scandir($this->directory . '/' . $namespace) ?: []) : [];

        return \in_array(mb_strtolower($fileName), array_map(mb_strtolower(...), $fileNames), true);
    }

    /**
     * @return array{string, string}
     */
    private function split(string $name): array
    {
        return [mb_substr(explode('/', $name)[0], 1), basename($name)];
    }
}
