<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\File\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandler;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\Adapter\Twig\Extension\NodeExtension;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\TemplateNamespaceHierarchyBuilderInterface;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyCollection;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\SalesChannel\File\Discovery\SalesChannelFile;
use Shopware\Core\System\SalesChannel\File\Event\SalesChannelFileTemplateResolveEvent;
use Shopware\Core\System\SalesChannel\File\Rendering\Extension\SalesChannelFileRenderParametersExtension;
use Shopware\Core\System\SalesChannel\File\Rendering\SalesChannelFileRenderer;
use Shopware\Core\System\SalesChannel\File\Rendering\SalesChannelFileTemplateOverrideLoader;
use Shopware\Core\System\SalesChannel\File\SalesChannelFileTemplateResolver;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SalesChannelFileRenderer::class)]
class SalesChannelFileRendererTest extends TestCase
{
    public function testOverridesParticipateInShopwareTemplateInheritance(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/llms.txt.twig' => '{% block content %}core{% endblock %}',
                '@Ucp/files/agentic/llms.txt.twig' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}plugin + {{ parent() }}{% endblock %}',
            ]),
        ]);
        $twig = new Environment($loader);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);

        $hierarchyBuilder = new NamespaceHierarchyBuilder([
            new SalesChannelFileRendererTestHierarchyBuilder(['Ucp' => 0, 'Framework' => -1]),
        ]);
        $templateFinder = new TemplateFinder($twig, $loader, '', new CurrentNamespaceHierarchy($hierarchyBuilder, $scopeDetector), $scopeDetector);

        $twig->addExtension(new NodeExtension($templateFinder, $scopeDetector));

        $seoUrlPlaceholderHandler = $this->createSeoUrlPlaceholderHandler();
        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, $hierarchyBuilder),
            $templateOverrideLoader,
            $seoUrlPlaceholderHandler,
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            'llms.txt',
            'files/agentic/llms.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/llms.txt.twig',
            [
                'Framework' => '@Framework/files/agentic/llms.txt.twig',
                'Ucp' => '@Ucp/files/agentic/llms.txt.twig',
            ],
        );

        $context = $this->createSalesChannelContext();

        $content = $renderer->render($file, $context, [
            'Ucp' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}merchant plugin + {{ parent() }}{% endblock %}',
            'Framework' => '{% block content %}merchant core{% endblock %}',
        ]);

        static::assertSame('merchant plugin + merchant core', $content);
        static::assertSame('plugin + core', $renderer->render($file, $context));
    }

    public function testLegacyLowercaseExtensionRendersUppercaseCoreTemplate(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/AGENTS.md.twig' => '{% block content %}core{% endblock %}',
                '@Ucp/files/agentic/agents.md.twig' => '{% sw_extends \'files/agentic/agents.md.twig\' %}{% block content %}plugin + {{ parent() }}{% endblock %}',
            ]),
        ]);
        $twig = new Environment($loader);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);
        $hierarchyBuilder = new NamespaceHierarchyBuilder([
            new SalesChannelFileRendererTestHierarchyBuilder(['Ucp' => 0, 'Framework' => -1]),
        ]);
        $templateFinder = new TemplateFinder($twig, $loader, '', new CurrentNamespaceHierarchy($hierarchyBuilder, $scopeDetector), $scopeDetector);
        $twig->addExtension(new NodeExtension($templateFinder, $scopeDetector));

        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, $hierarchyBuilder),
            $templateOverrideLoader,
            $this->createSeoUrlPlaceholderHandler(),
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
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

        static::assertSame('plugin + merchant core', $renderer->render($file, $this->createSalesChannelContext(), [
            'Framework' => '{% block content %}merchant core{% endblock %}',
        ]));
    }

    /**
     * @param array<string, string> $templates
     */
    #[DataProvider('caseVariantTemplateProvider')]
    public function testCaseVariantTemplatesRenderEachExtensionOnce(array $templates, bool $caseInsensitiveFileSystem, string $expected): void
    {
        // sw_extends resolves the parent at compile time, and compiled classes outlive a data set within one process.
        // A unique comment keeps a template shared by two setups from reusing the parent of the other setup.
        $setup = Uuid::randomHex();
        $templates = array_map(static fn (string $code): string => $code . '{# ' . $setup . ' #}', $templates);

        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            $caseInsensitiveFileSystem ? new SalesChannelFileRendererTestCaseInsensitiveLoader($templates) : new ArrayLoader($templates),
        ]);
        $twig = new Environment($loader);

        $hierarchy = [];
        $templatePaths = [];
        foreach (array_keys($templates) as $templateName) {
            [$namespace, $templatePath] = explode('/', mb_substr($templateName, 1), 2);
            $hierarchy[$namespace] = -\count($hierarchy);
            $templatePaths[$templatePath] = $templatePath;
        }
        ksort($templatePaths, \SORT_STRING);
        $templatePaths = array_values($templatePaths);

        $templateFinder = $this->createTemplateFinder($twig, $loader, $hierarchy);
        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, $hierarchy),
            $templateOverrideLoader,
            $this->createSeoUrlPlaceholderHandler(),
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            'AGENTS.md',
            $templatePaths[0],
            'text/markdown; charset=utf-8',
            $templatePaths[0],
            [],
            $templatePaths,
        );

        static::assertSame($expected, $renderer->render($file, $this->createSalesChannelContext()));
    }

    /**
     * Templates are listed from the highest to the lowest namespace priority.
     *
     * @return iterable<string, array{array<string, string>, bool, string}>
     */
    public static function caseVariantTemplateProvider(): iterable
    {
        $core = '{% block content %}core{% endblock %}';
        $extending = static fn (string $name, string $parent): string => \sprintf(
            '{%% sw_extends \'files/agentic/%s\' %%}{%% block content %%}%s + {{ parent() }}{%% endblock %%}',
            $parent,
            $name,
        );

        foreach ([true, false] as $caseInsensitiveFileSystem) {
            $fileSystem = $caseInsensitiveFileSystem ? 'case-insensitive' : 'case-sensitive';

            yield 'lower-case extension extends its own spelling, ' . $fileSystem => [
                [
                    '@Ucp/files/agentic/agents.md.twig' => $extending('ucp', 'agents.md.twig'),
                    '@Framework/files/agentic/AGENTS.md.twig' => $core,
                ],
                $caseInsensitiveFileSystem,
                'ucp + core',
            ];

            yield 'lower-case extension extends the core spelling, ' . $fileSystem => [
                [
                    '@Ucp/files/agentic/agents.md.twig' => $extending('ucp', 'AGENTS.md.twig'),
                    '@Framework/files/agentic/AGENTS.md.twig' => $core,
                ],
                $caseInsensitiveFileSystem,
                'ucp + core',
            ];

            yield 'lower-case extension above an upper-case extension, ' . $fileSystem => [
                [
                    '@Ucp/files/agentic/agents.md.twig' => $extending('ucp', 'agents.md.twig'),
                    '@Second/files/agentic/AGENTS.md.twig' => $extending('second', 'AGENTS.md.twig'),
                    '@Framework/files/agentic/AGENTS.md.twig' => $core,
                ],
                $caseInsensitiveFileSystem,
                'ucp + second + core',
            ];
        }

        // A case-sensitive file system still drops a template in the next setups, see the issue linked in the PR.
        yield 'upper-case extension above a lower-case extension, case-insensitive' => [
            [
                '@Second/files/agentic/AGENTS.md.twig' => $extending('second', 'AGENTS.md.twig'),
                '@Ucp/files/agentic/agents.md.twig' => $extending('ucp', 'agents.md.twig'),
                '@Framework/files/agentic/AGENTS.md.twig' => $core,
            ],
            true,
            'second + ucp + core',
        ];

        yield 'folder case variant above the core spelling, case-insensitive' => [
            [
                '@Second/files/agentic/.Well-Known/ai-catalog.json.twig' => $extending('second', '.Well-Known/ai-catalog.json.twig'),
                '@Ucp/files/agentic/.well-known/ai-catalog.json.twig' => $extending('ucp', '.well-known/ai-catalog.json.twig'),
                '@Framework/files/agentic/.well-known/ai-catalog.json.twig' => $core,
            ],
            true,
            'second + ucp + core',
        ];

        yield 'folder case variant below the core spelling, case-insensitive' => [
            [
                '@Ucp/files/agentic/.well-known/ai-catalog.json.twig' => $extending('ucp', '.well-known/ai-catalog.json.twig'),
                '@Second/files/agentic/.Well-Known/ai-catalog.json.twig' => $extending('second', '.Well-Known/ai-catalog.json.twig'),
                '@Framework/files/agentic/.well-known/ai-catalog.json.twig' => $core,
            ],
            true,
            'ucp + second + core',
        ];
    }

    public function testRenderEntryIsResolvedThroughTemplateFinderInsteadOfDiscoveredSourceOrder(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/llms.txt.twig' => '{% block content %}core{% endblock %}',
                '@Ucp/files/agentic/llms.txt.twig' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}plugin + {{ parent() }}{% endblock %}',
            ]),
        ]);
        $twig = new Environment($loader);
        $templateFinder = $this->createTemplateFinder($twig, $loader);

        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader),
            $templateOverrideLoader,
            $this->createSeoUrlPlaceholderHandler(),
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            'llms.txt',
            'files/agentic/llms.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/llms.txt.twig',
            [
                'Ucp' => '@Ucp/files/agentic/llms.txt.twig',
                'Framework' => '@Framework/files/agentic/llms.txt.twig',
            ],
        );

        static::assertSame('plugin + core', $renderer->render($file, $this->createSalesChannelContext()));
    }

    public function testSalesChannelSpecificTemplateHierarchyIsResolvedBeforeRendering(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/llms.txt.twig' => '{% block content %}core{% endblock %}',
                '@Ucp/files/agentic/llms.txt.twig' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}plugin + {{ parent() }}{% endblock %}',
            ]),
        ]);
        $twig = new Environment($loader);
        $hierarchyBuilder = new SalesChannelFileRendererTestMutableHierarchyBuilder(['Framework' => 0]);
        $templateFinder = $this->createTemplateFinder($twig, $loader, $hierarchyBuilder);
        $context = $this->createSalesChannelContext();
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(SalesChannelFileTemplateResolveEvent::class, static function (SalesChannelFileTemplateResolveEvent $event) use ($context, $hierarchyBuilder): void {
            static::assertSame($context->getSalesChannelId(), $event->salesChannelId);

            $hierarchyBuilder->setHierarchy(['Ucp' => 0, 'Framework' => -1]);
        });

        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, $hierarchyBuilder, $eventDispatcher),
            $templateOverrideLoader,
            $this->createSeoUrlPlaceholderHandler(),
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            'llms.txt',
            'files/agentic/llms.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/llms.txt.twig',
            [],
        );

        $content = $renderer->render($file, $context, [
            'Ucp' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}merchant plugin + {{ parent() }}{% endblock %}',
        ]);

        static::assertSame('merchant plugin + core', $content);
    }

    public function testExtensionProvidedBaseTemplateCanBeExtended(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@VendorBase/files/agentic/vendor.txt.twig' => '{% block content %}vendor base{% endblock %}',
                '@Ucp/files/agentic/vendor.txt.twig' => '{% sw_extends \'files/agentic/vendor.txt.twig\' %}{% block content %}ucp + {{ parent() }}{% endblock %}',
            ]),
        ]);
        $twig = new Environment($loader);
        $hierarchy = ['Ucp' => 0, 'VendorBase' => -1];
        $templateFinder = $this->createTemplateFinder($twig, $loader, $hierarchy);

        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, $hierarchy),
            $templateOverrideLoader,
            $this->createSeoUrlPlaceholderHandler(),
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            'vendor.txt',
            'files/agentic/vendor.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/vendor.txt.twig',
            [
                'Ucp' => '@Ucp/files/agentic/vendor.txt.twig',
                'VendorBase' => '@VendorBase/files/agentic/vendor.txt.twig',
            ],
        );

        static::assertSame('ucp + vendor base', $renderer->render($file, $this->createSalesChannelContext()));
    }

    public function testUserProvidedContentIsRenderedThroughDedicatedBlock(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/llms.txt.twig' => '{% block content %}core{% block user_provided_content %}{% endblock %}{% endblock %}',
                '@Ucp/files/agentic/llms.txt.twig' => '{% sw_extends \'files/agentic/llms.txt.twig\' %}{% block content %}plugin + {{ parent() }}{% endblock %}',
            ]),
        ]);
        $twig = new Environment($loader);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);

        $hierarchyBuilder = new NamespaceHierarchyBuilder([
            new SalesChannelFileRendererTestHierarchyBuilder(['Ucp' => 0, 'Framework' => -1]),
        ]);
        $templateFinder = new TemplateFinder($twig, $loader, '', new CurrentNamespaceHierarchy($hierarchyBuilder, $scopeDetector), $scopeDetector);

        $twig->addExtension(new NodeExtension($templateFinder, $scopeDetector));

        $seoUrlPlaceholderHandler = $this->createSeoUrlPlaceholderHandler();
        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, $hierarchyBuilder),
            $templateOverrideLoader,
            $seoUrlPlaceholderHandler,
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            'llms.txt',
            'files/agentic/llms.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/llms.txt.twig',
            [
                'Framework' => '@Framework/files/agentic/llms.txt.twig',
                'Ucp' => '@Ucp/files/agentic/llms.txt.twig',
            ],
        );

        $context = $this->createSalesChannelContext();

        $content = $renderer->render($file, $context, [
            'user_provided_content' => '{{ salesChannel.name }} must stay literal.',
        ]);

        static::assertSame('plugin + core{{ salesChannel.name }} must stay literal.', $content);
    }

    public function testSeoUrlPlaceholdersAreReplacedAfterRendering(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $placeholder = SeoUrlPlaceholderHandler::DOMAIN_PLACEHOLDER . '/search#';
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/llms.txt.twig' => 'Search: ' . $placeholder,
            ]),
        ]);
        $twig = new Environment($loader);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);

        $hierarchyBuilder = new NamespaceHierarchyBuilder([
            new SalesChannelFileRendererTestHierarchyBuilder(['Framework' => 0]),
        ]);
        $templateFinder = new TemplateFinder($twig, $loader, '', new CurrentNamespaceHierarchy($hierarchyBuilder, $scopeDetector), $scopeDetector);

        $twig->addExtension(new NodeExtension($templateFinder, $scopeDetector));

        $context = $this->createSalesChannelContext();

        $seoUrlPlaceholderHandler = $this->createMock(SeoUrlPlaceholderHandlerInterface::class);
        $seoUrlPlaceholderHandler
            ->expects($this->once())
            ->method('replace')
            ->with('Search: ' . $placeholder, '', $context)
            ->willReturn('Search: /search');

        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, $hierarchyBuilder),
            $templateOverrideLoader,
            $seoUrlPlaceholderHandler,
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            'llms.txt',
            'files/agentic/llms.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/llms.txt.twig',
            [
                'Framework' => '@Framework/files/agentic/llms.txt.twig',
            ],
        );

        static::assertSame('Search: /search', $renderer->render($file, $context));
    }

    public function testSalesChannelIsReloadedWithLanguagesAndCurrenciesForTwig(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/llms.txt.twig' => '{{ salesChannel.name }}: {{ salesChannel.languages|length }}/{{ salesChannel.currencies|length }}',
            ]),
        ]);
        $twig = new Environment($loader);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);

        $hierarchyBuilder = new NamespaceHierarchyBuilder([
            new SalesChannelFileRendererTestHierarchyBuilder(['Framework' => 0]),
        ]);
        $templateFinder = new TemplateFinder($twig, $loader, '', new CurrentNamespaceHierarchy($hierarchyBuilder, $scopeDetector), $scopeDetector);

        $twig->addExtension(new NodeExtension($templateFinder, $scopeDetector));

        $contextSalesChannel = $this->createSalesChannel('Context sales channel');
        $context = $this->createSalesChannelContext($contextSalesChannel);

        $reloadedSalesChannel = $this->createSalesChannel(
            'Reloaded sales channel',
            new LanguageCollection([$this->createLanguage()]),
            new CurrencyCollection([$this->createCurrency()])
        );

        $salesChannelRepository = $this->createSalesChannelRepository(
            $reloadedSalesChannel,
            static function (Criteria $criteria) use ($contextSalesChannel): void {
                static::assertSame([$contextSalesChannel->getId()], $criteria->getIds());

                $associations = $criteria->getAssociations();
                static::assertArrayHasKey('languages', $associations);
                static::assertArrayHasKey('translationCode', $associations['languages']->getAssociations());
                static::assertArrayHasKey('currencies', $associations);
                static::assertArrayHasKey('domains', $associations);
            }
        );

        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, $hierarchyBuilder),
            $templateOverrideLoader,
            $this->createSeoUrlPlaceholderHandler(),
            $salesChannelRepository,
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            'llms.txt',
            'files/agentic/llms.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/llms.txt.twig',
            [
                'Framework' => '@Framework/files/agentic/llms.txt.twig',
            ],
        );

        static::assertSame('Reloaded sales channel: 1/1', $renderer->render($file, $context));
    }

    public function testDefaultParametersDoNotCreateFileSpecificContext(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/.well-known/ai-catalog.json.twig' => '{{ salesChannelFileContext|default("none") }}',
            ]),
        ]);
        $twig = new Environment($loader);
        $templateFinder = $this->createTemplateFinder($twig, $loader, ['Framework' => 0]);

        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, ['Framework' => 0]),
            $templateOverrideLoader,
            $this->createSeoUrlPlaceholderHandler(),
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher()
        );

        $file = new SalesChannelFile(
            'agentic',
            '.well-known/ai-catalog.json',
            'files/agentic/.well-known/ai-catalog.json.twig',
            'application/json; charset=utf-8',
            'files/agentic/.well-known/ai-catalog.json.twig',
            [
                'Framework' => '@Framework/files/agentic/.well-known/ai-catalog.json.twig',
            ],
        );

        static::assertSame(
            'none',
            $renderer->render($file, $this->createSalesChannelContext())
        );
    }

    public function testRenderParametersCanBeExtendedForSpecificFile(): void
    {
        $templateOverrideLoader = new SalesChannelFileTemplateOverrideLoader();
        $loader = new ChainLoader([
            $templateOverrideLoader,
            new ArrayLoader([
                '@Framework/files/agentic/llms.txt.twig' => '{{ customAgenticValue }}',
            ]),
        ]);
        $twig = new Environment($loader);
        $templateFinder = $this->createTemplateFinder($twig, $loader, ['Framework' => 0]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SalesChannelFileRenderParametersExtension::onPost(), static function (SalesChannelFileRenderParametersExtension $extension): void {
            if ($extension->file->fileName !== 'llms.txt') {
                return;
            }

            \assert(\is_array($extension->result));
            $extension->result['customAgenticValue'] = 'extended';
        });

        $renderer = new SalesChannelFileRenderer(
            $twig,
            $this->createTemplateResolver($templateFinder, $loader, ['Framework' => 0]),
            $templateOverrideLoader,
            $this->createSeoUrlPlaceholderHandler(),
            $this->createSalesChannelRepository(),
            $this->createExtensionDispatcher($dispatcher)
        );

        $file = new SalesChannelFile(
            'agentic',
            'llms.txt',
            'files/agentic/llms.txt.twig',
            'text/plain; charset=utf-8',
            'files/agentic/llms.txt.twig',
            [
                'Framework' => '@Framework/files/agentic/llms.txt.twig',
            ],
        );

        static::assertSame('extended', $renderer->render($file, $this->createSalesChannelContext()));
    }

    private function createSeoUrlPlaceholderHandler(): SeoUrlPlaceholderHandlerInterface&Stub
    {
        $seoUrlPlaceholderHandler = static::createStub(SeoUrlPlaceholderHandlerInterface::class);
        $seoUrlPlaceholderHandler
            ->method('replace')
            ->willReturnArgument(0);

        return $seoUrlPlaceholderHandler;
    }

    /**
     * @param array<string, int> $hierarchy
     */
    private function createTemplateFinder(
        Environment $twig,
        ChainLoader $loader,
        array|TemplateNamespaceHierarchyBuilderInterface $hierarchy = ['Ucp' => 0, 'Framework' => -1]
    ): TemplateFinder {
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);

        $templateFinder = new TemplateFinder(
            $twig,
            $loader,
            '',
            new CurrentNamespaceHierarchy($this->createNamespaceHierarchyBuilder($hierarchy), $scopeDetector),
            $scopeDetector,
        );

        $twig->addExtension(new NodeExtension($templateFinder, $scopeDetector));

        return $templateFinder;
    }

    /**
     * @param array<string, int> $hierarchy
     */
    private function createTemplateResolver(
        TemplateFinder $templateFinder,
        ChainLoader $loader,
        NamespaceHierarchyBuilder|array|TemplateNamespaceHierarchyBuilderInterface $hierarchy = ['Ucp' => 0, 'Framework' => -1],
        ?EventDispatcher $eventDispatcher = null
    ): SalesChannelFileTemplateResolver {
        return new SalesChannelFileTemplateResolver(
            $templateFinder,
            $this->createNamespaceHierarchyBuilder($hierarchy),
            $loader,
            $eventDispatcher ?? new EventDispatcher(),
        );
    }

    /**
     * @param array<string, int> $hierarchy
     */
    private function createNamespaceHierarchyBuilder(NamespaceHierarchyBuilder|array|TemplateNamespaceHierarchyBuilderInterface $hierarchy): NamespaceHierarchyBuilder
    {
        if ($hierarchy instanceof NamespaceHierarchyBuilder) {
            return $hierarchy;
        }

        return new NamespaceHierarchyBuilder([
            \is_array($hierarchy) ? new SalesChannelFileRendererTestHierarchyBuilder($hierarchy) : $hierarchy,
        ]);
    }

    private function createSalesChannelContext(?SalesChannelEntity $salesChannel = null, ?string $domainId = null): SalesChannelContext&Stub
    {
        $salesChannel ??= $this->createSalesChannel('Context sales channel');
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn($salesChannel->getId());
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $context->method('getDomainId')->willReturn($domainId);

        return $context;
    }

    /**
     * @param \Closure(Criteria, Context): void|null $criteriaAssertion
     *
     * @return EntityRepository<SalesChannelCollection>&Stub
     */
    private function createSalesChannelRepository(?SalesChannelEntity $salesChannel = null, ?\Closure $criteriaAssertion = null): EntityRepository&Stub
    {
        $repository = static::createStub(EntityRepository::class);
        $repository
            ->method('search')
            ->willReturnCallback(static function (Criteria $criteria, Context $context) use ($salesChannel, $criteriaAssertion): EntitySearchResult {
                if ($criteriaAssertion !== null) {
                    $criteriaAssertion($criteria, $context);
                }

                return new EntitySearchResult(
                    SalesChannelDefinition::ENTITY_NAME,
                    $salesChannel instanceof SalesChannelEntity ? 1 : 0,
                    new SalesChannelCollection($salesChannel instanceof SalesChannelEntity ? [$salesChannel] : []),
                    null,
                    $criteria,
                    $context
                );
            });

        return $repository;
    }

    private function createExtensionDispatcher(?EventDispatcher $eventDispatcher = null): ExtensionDispatcher
    {
        return new ExtensionDispatcher($eventDispatcher ?? new EventDispatcher());
    }

    private function createSalesChannel(
        string $name,
        ?LanguageCollection $languages = null,
        ?CurrencyCollection $currencies = null,
    ): SalesChannelEntity {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());
        $salesChannel->setName($name);

        if ($languages !== null) {
            $salesChannel->setLanguages($languages);
        }

        if ($currencies !== null) {
            $salesChannel->setCurrencies($currencies);
        }

        return $salesChannel;
    }

    private function createLanguage(): LanguageEntity
    {
        $language = new LanguageEntity();
        $language->setId(Uuid::randomHex());
        $language->setName('English');

        return $language;
    }

    private function createCurrency(): CurrencyEntity
    {
        $currency = new CurrencyEntity();
        $currency->setId(Uuid::randomHex());
        $currency->setIsoCode('EUR');
        $currency->setName('Euro');

        return $currency;
    }
}

/**
 * @internal
 */
final readonly class SalesChannelFileRendererTestHierarchyBuilder implements TemplateNamespaceHierarchyBuilderInterface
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
 *
 * Behaves like Twig's filesystem loader on a case-insensitive file system: a template exists under any spelling
 * of its path, every spelling loads the same file, and it is compiled separately for each requested spelling.
 */
final readonly class SalesChannelFileRendererTestCaseInsensitiveLoader implements LoaderInterface
{
    /**
     * @var array<string, string>
     */
    private array $templates;

    /**
     * @param array<string, string> $templates
     */
    public function __construct(array $templates)
    {
        $this->templates = array_change_key_case($templates, \CASE_LOWER);
    }

    public function getSourceContext(string $name): Source
    {
        $code = $this->templates[mb_strtolower($name)] ?? throw new LoaderError(\sprintf('Template "%s" is not defined.', $name));

        // The lower-case name stands for the one file behind every spelling
        return new Source($code, $name, mb_strtolower($name));
    }

    public function getCacheKey(string $name): string
    {
        // Keyed by the requested spelling like a file path, and by the source like in Twig's ArrayLoader.
        return $name . ':' . $this->getSourceContext($name)->getCode();
    }

    public function isFresh(string $name, int $time): bool
    {
        return true;
    }

    public function exists(string $name): bool
    {
        return \array_key_exists(mb_strtolower($name), $this->templates);
    }
}

/**
 * @internal
 */
final class SalesChannelFileRendererTestMutableHierarchyBuilder implements TemplateNamespaceHierarchyBuilderInterface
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
