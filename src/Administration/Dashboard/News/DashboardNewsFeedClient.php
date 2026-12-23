<?php declare(strict_types=1);

namespace Shopware\Administration\Dashboard\News;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 */
#[Package('after-sales')]
readonly class DashboardNewsFeedClient
{
    private const CACHE_KEY = 'dashboard_news_feed';
    private const TTL = 3600;
    private const ERROR_TTL = 600;
    private const TIMEOUT = 2.0;
    private const MAX_BYTES = 262144;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private string $feedUrl,
    ) {
    }

    /**
     * @return list<mixed>
     */
    public function getItems(): array
    {
        if ($this->feedUrl === '') {
            return [];
        }

        // One entry per feed URL, so a changed URL never serves the feed of the old one
        return $this->cache->get(self::CACHE_KEY . '_' . Hasher::hash($this->feedUrl), function (ItemInterface $item): array {
            try {
                $items = $this->fetch();
            } catch (\Throwable $e) {
                $this->logger->warning('Could not load the dashboard news feed', ['exception' => $e]);
                $item->expiresAfter(self::ERROR_TTL);

                return [];
            }

            $item->expiresAfter(self::TTL);

            return $items;
        });
    }

    /**
     * @return list<mixed>
     */
    private function fetch(): array
    {
        $response = $this->httpClient->request('GET', $this->feedUrl, ['timeout' => self::TIMEOUT, 'max_duration' => self::TIMEOUT, 'max_redirects' => 0]);

        if ($response->getStatusCode() !== 200) {
            throw DashboardNewsException::unexpectedStatusCode($response->getStatusCode());
        }

        $body = '';
        foreach ($this->httpClient->stream($response) as $chunk) {
            $body .= $chunk->getContent();

            if (\strlen($body) > self::MAX_BYTES) {
                $response->cancel();

                throw DashboardNewsException::feedTooBig();
            }
        }

        $feed = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($feed) || ($feed['version'] ?? null) !== 1 || !\is_array($feed['items'] ?? null) || !array_is_list($feed['items'])) {
            throw DashboardNewsException::unsupportedFeed();
        }

        return $feed['items'];
    }
}
