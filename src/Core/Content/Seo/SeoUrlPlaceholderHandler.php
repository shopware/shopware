<?php declare(strict_types=1);

namespace Shopware\Core\Content\Seo;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Profiling\Profiler;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

#[Package('inventory')]
class SeoUrlPlaceholderHandler implements SeoUrlPlaceholderHandlerInterface
{
    final public const DOMAIN_PLACEHOLDER = '124c71d524604ccbad6042edce3ac799';

    private const BATCH_SIZE = 1000;

    /**
     * @internal
     */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly RouterInterface $router,
        private readonly Connection $connection
    ) {
    }

    /**
     * @param string $name
     * @param array<string, string> $parameters
     */
    public function generate($name, array $parameters = []): string
    {
        $path = $this->router->generate($name, $parameters);

        $request = $this->requestStack->getMainRequest();

        // getBaseUrl() includes the script name (e.g. /subdir/index.php), getBasePath() does not.
        // The domain never contains it, and placeholders are cached across requests.
        $stripped = $this->removePrefix($path, $request ? $request->getBaseUrl() : '');
        if ($stripped === $path) {
            $stripped = $this->removePrefix($path, $request ? $request->getBasePath() : '');
        }

        return self::DOMAIN_PLACEHOLDER . $stripped . '#';
    }

    public function replace(string $content, string $host, SalesChannelContext $context): string
    {
        return Profiler::trace('seo-url-replacer', function () use ($content, $host, $context): string {
            // Cheap literal pre-check before running the regex engine over the whole response body.
            // The placeholder is a fixed marker with no regex meta-characters, so its literal presence
            // is a necessary condition for any match. Avoids two full-body regex passes on responses
            // without placeholders (e.g. JSON/AJAX responses routed through the same replacer).
            if (!str_contains($content, self::DOMAIN_PLACEHOLDER)) {
                return $content;
            }

            $matches = [];

            if (preg_match_all('/' . self::DOMAIN_PLACEHOLDER . '[^#]*#/', $content, $matches)) {
                $mapping = $this->createDefaultMapping($matches[0]);
                $seoMapping = $this->createSeoMapping($context, $mapping);
                foreach ($seoMapping as $key => $value) {
                    if ($context->getSalesChannel()->getTypeId() !== Defaults::SALES_CHANNEL_TYPE_API) {
                        $seoMapping[$key] = $host . '/' . ltrim($value, '/');

                        continue;
                    }

                    $externalStorefrontDomain = $this->getExternalStorefrontDomain($context);
                    if ($externalStorefrontDomain === null) {
                        continue;
                    }
                    $seoMapping[$key] = rtrim($externalStorefrontDomain, '/') . '/' . ltrim($value, '/');
                }

                return (string) \preg_replace_callback('/' . self::DOMAIN_PLACEHOLDER . '[^#]*#/', static fn (array $match) => $seoMapping[$match[0]], $content);
            }

            return $content;
        });
    }

    private function getExternalStorefrontDomain(SalesChannelContext $context): ?string
    {
        foreach ($context->getSalesChannel()->getDomains() ?? [] as $domain) {
            if (!$domain->getIsExternalStorefront() || $domain->getLanguageId() !== $context->getLanguageId()) {
                continue;
            }

            return $domain->getUrl();
        }

        return null;
    }

    /**
     * @param list<string> $matches
     *
     * @return array<string, string>
     */
    private function createDefaultMapping(array $matches): array
    {
        $mapping = [];
        $placeholder = \strlen(self::DOMAIN_PLACEHOLDER);
        foreach ($matches as $match) {
            // remove self::DOMAIN_PLACEHOLDER from start
            // remove # from end
            $mapping[$match] = str_replace('\/', '/', substr((string) $match, $placeholder, -1));
        }

        return $mapping;
    }

    /**
     * @param array<string, string> $mapping
     *
     * @return array<string, string>
     */
    private function createSeoMapping(SalesChannelContext $context, array $mapping): array
    {
        if ($mapping === []) {
            return [];
        }

        $query = new QueryBuilder($this->connection);
        $query->setTitle('seo_url::replacement');
        $query->addSelect('seo_path_info', 'path_info', 'sales_channel_id');

        $query->from('seo_url');
        $query->andWhere('seo_url.is_canonical = 1');
        $query->andWhere('seo_url.path_info IN (:pathInfo)');
        $query->andWhere('seo_url.language_id = :languageId');
        $query->andWhere('seo_url.sales_channel_id = :salesChannelId OR seo_url.sales_channel_id IS NULL');
        $query->andWhere('seo_url.is_deleted = 0');
        $query->setParameter('languageId', Uuid::fromHexToBytes($context->getLanguageId()));
        $query->setParameter('salesChannelId', Uuid::fromHexToBytes($context->getSalesChannelId()));

        $seoPathInfos = [];

        /**
         * Keep reads batched even with idx.path_info: large IN lists can exceed MySQL 8's
         * range_optimizer_max_mem_size (default 8388608 bytes / 8 MiB), causing warning 3170
         * and a much slower plan that abandons the composite index's range access.
         * Batches of 1000 unique paths leave headroom for range optimization without requiring server tuning;
         * the safe size depends on the query and indexes, so larger batches are not necessarily faster.
         */
        foreach (array_chunk(array_unique($mapping), self::BATCH_SIZE) as $paths) {
            $query->setParameter('pathInfo', $paths, ArrayParameterType::STRING);
            $seoUrls = $query->executeQuery()->fetchAllAssociative();

            foreach ($seoUrls as $seoUrl) {
                $pathInfo = (string) $seoUrl['path_info'];

                // prefer sales channel specific seo urls
                if ($seoUrl['sales_channel_id'] === null && isset($seoPathInfos[$pathInfo])) {
                    continue;
                }

                $seoPathInfo = trim((string) $seoUrl['seo_path_info']);
                if ($seoPathInfo === '') {
                    continue;
                }
                $seoPathInfos[$pathInfo] = $seoPathInfo;
            }
        }

        foreach ($mapping as $match => $pathInfo) {
            if (isset($seoPathInfos[$pathInfo])) {
                $mapping[$match] = $seoPathInfos[$pathInfo];
            }
        }

        return $mapping;
    }

    private function removePrefix(string $subject, string $prefix): string
    {
        if (!$prefix || mb_strpos($subject, $prefix) !== 0) {
            return $subject;
        }

        return mb_substr($subject, mb_strlen($prefix));
    }
}
