<?php declare(strict_types=1);

namespace Shopware\Core\Content\Seo;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlEntity;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlMapping;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteConfig;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Twig\TwigVariableParser;
use Shopware\Core\Framework\Adapter\Twig\TwigVariableParserFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\RepositoryIterator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;

#[Package('inventory')]
class SeoUrlGenerator
{
    final public const ESCAPE_SLUGIFY = 'slugifyurlencode';

    private const ERROR_EMPTY_SEO_PATH_INFO = 'The SEO URL template rendered an empty path';

    private const ERROR_TEMPLATE_NOT_RENDERABLE = 'The SEO URL template could not be rendered';

    private readonly TwigVariableParser $twigVariableParser;

    /**
     * @internal
     *
     * @param positive-int $indexingBatchSize
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $definitionRegistry,
        private readonly RouterInterface $router,
        private readonly RequestStack $requestStack,
        private readonly Environment $twig,
        TwigVariableParserFactory $parserFactory,
        private readonly LoggerInterface $logger,
        private readonly int $indexingBatchSize = ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE,
    ) {
        $this->twigVariableParser = $parserFactory->getParser($twig);
    }

    /**
     * @param list<string|array<string, string>> $ids
     *
     * @return iterable<SeoUrlEntity>
     */
    public function generate(array $ids, string $template, SeoUrlRouteInterface $route, Context $context, SalesChannelEntity $salesChannel): iterable
    {
        if (trim($template) === '') {
            return [];
        }

        $criteria = new Criteria($ids);

        $config = $route->getConfig();

        $repository = $this->definitionRegistry->getRepository($config->getDefinition()->getEntityName());

        if ($salesChannel->getTypeId() === Defaults::SALES_CHANNEL_TYPE_API) {
            $domain = $salesChannel->getDomains()
                ?->firstWhere(static fn (SalesChannelDomainEntity $domain): bool => $domain->getIsExternalStorefront()
                    && $domain->getLanguageId() === $context->getLanguageId());

            if ($domain === null) {
                return [];
            }
        }

        if ($this->loadTwigTemplate($config, $template)) {
            $associations = $this->getAssociations($template, $repository->getDefinition());
            $criteria->addAssociations($associations);

            // after the associations of the template, so the route can restrict them, e.g. to the sales channel
            $route->prepareCriteria($criteria, $salesChannel);

            $templateName = $this->getTemplateName($template);
            $criteria->setLimit($this->indexingBatchSize);
            // A route's sort order or offset applies to the whole result set, across ID batches.
            if ($criteria->getSorting() !== [] || $criteria->getOffset() > 0) {
                $iterator = $context->enableInheritance(static fn (Context $context): RepositoryIterator => new RepositoryIterator($repository, $context, $criteria));
                while ($searchResult = $iterator->fetch()) {
                    yield from $this->generateUrls($route, $config, $salesChannel, $searchResult, $templateName);
                }

                return;
            }

            foreach (array_chunk(array_unique($criteria->getIds(), \SORT_REGULAR), $this->indexingBatchSize) as $chunk) {
                $criteria->setIds($chunk);
                $searchResult = $context->enableInheritance(
                    static fn (Context $context): EntitySearchResult => $repository->search($criteria, $context)
                );

                yield from $this->generateUrls($route, $config, $salesChannel, $searchResult, $templateName);
            }
        }
    }

    /**
     * @internal
     *
     * @return array<string>
     */
    public function getAssociations(string $template, EntityDefinition $definition): array
    {
        try {
            $variables = $this->twigVariableParser->parse($template);
        } catch (\Exception $e) {
            throw SeoException::invalidTemplate($e->getMessage());
        }

        $associations = [];
        foreach ($variables as $variable) {
            $fields = EntityDefinitionQueryHelper::getFieldsOfAccessor($definition, $variable, true);

            $lastField = array_last($fields);

            $runtime = new Runtime();

            if ($lastField instanceof Field && $lastField->getFlag(Runtime::class)) {
                $associations = array_merge($associations, $runtime->getDepends());
            }

            $associations[] = EntityDefinitionQueryHelper::getAssociationPath($variable, $definition);
        }

        return array_filter(array_unique($associations));
    }

    /**
     * @param EntitySearchResult<EntityCollection<covariant Entity>> $searchResult
     *
     * @return iterable<SeoUrlEntity>
     */
    private function generateUrls(
        SeoUrlRouteInterface $seoUrlRoute,
        SeoUrlRouteConfig $config,
        SalesChannelEntity $salesChannel,
        EntitySearchResult $searchResult,
        string $templateName,
    ): iterable {
        $request = $this->requestStack->getMainRequest();

        $basePath = $request ? $request->getBasePath() : '';

        $entities = $searchResult->getEntities();

        foreach ($entities as $entity) {
            $seoUrl = new SeoUrlEntity();
            $seoUrl->setForeignKey($entity->getUniqueIdentifier());

            $seoUrl->setIsCanonical(true);
            $seoUrl->setIsModified(false);
            $seoUrl->setIsDeleted(false);

            $mapping = $seoUrlRoute->getMapping($entity, $salesChannel);

            $seoUrl->setError($mapping->getError());

            $pathInfo = $this->router->generate($config->getTargetRouteName(), $mapping->getInfoPathContext());
            $pathInfo = $this->removePrefix($pathInfo, $basePath);

            $seoUrl->setPathInfo($pathInfo);

            $seoPathInfo = $this->getSeoPathInfo($mapping, $config, $templateName);

            if ($seoPathInfo === null || $seoPathInfo === '') {
                $error = $seoPathInfo === null ? self::ERROR_TEMPLATE_NOT_RENDERABLE : self::ERROR_EMPTY_SEO_PATH_INFO;

                // Yielded with an error rather than skipped: skipping drops the entity from
                // the persisted set, which makes SeoUrlPersister mark the existing SEO URL
                // as deleted, so the storefront starts answering 404 for it.
                $seoUrl->setError($mapping->getError() ?? $error);
                $seoPathInfo = '';
            }

            $seoUrl->setSeoPathInfo($seoPathInfo);
            $seoUrl->setSalesChannelId($salesChannel->getId());

            yield $seoUrl;
        }
    }

    private function getSeoPathInfo(SeoUrlMapping $mapping, SeoUrlRouteConfig $config, string $templateName): ?string
    {
        try {
            return trim($this->twig->render($templateName, $mapping->getSeoPathInfoContext()));
        } catch (Error $error) {
            $this->logger->warning('Error received on rendering SEO URL template', [
                'exception' => $error,
                'mapping_entity_type' => $mapping->getEntity()::class,
                'mapping_error' => $mapping->getError(),
                'mapping_info_path' => $mapping->getInfoPathContext(),
                'mapping' => $mapping,
            ]);

            if (!$config->getSkipInvalid()) {
                throw SeoException::invalidTemplate('Error: ' . $error->getMessage());
            }

            return null;
        }
    }

    private function loadTwigTemplate(SeoUrlRouteConfig $config, string $template): bool
    {
        $templateName = $this->getTemplateName($template);
        $template = '{% autoescape \'' . self::ESCAPE_SLUGIFY . "' %}$template{% endautoescape %}";
        $this->twig->setLoader(new ChainLoader([
            new ArrayLoader([$templateName => $template]),
            $this->twig->getLoader(),
        ]));

        try {
            $this->twig->load($templateName);
        } catch (SyntaxError $syntaxError) {
            $this->logger->warning('Error initializing SEO URL template', [
                'exception' => $syntaxError,
                'template' => $template,
                'template_name' => $templateName,
            ]);

            if (!$config->getSkipInvalid()) {
                throw SeoException::invalidTemplate('Syntax error: ' . $syntaxError->getMessage());
            }

            return false;
        }

        return true;
    }

    private function getTemplateName(string $template): string
    {
        return 'seo_url_template_' . Hasher::hash($template);
    }

    private function removePrefix(string $subject, string $prefix): string
    {
        if (!$prefix || mb_strpos($subject, $prefix) !== 0) {
            return $subject;
        }

        return mb_substr($subject, mb_strlen($prefix));
    }
}
