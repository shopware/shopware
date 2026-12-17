<?php declare(strict_types=1);

namespace Shopware\Administration\Dashboard\News;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 */
#[Package('after-sales')]
readonly class DashboardNewsFeedClient
{
    private const FRESH_CACHE_KEY = 'dashboard_news_feed';
    private const LAST_GOOD_CACHE_KEY = 'dashboard_news_feed_last_good';
    private const ERROR_CACHE_KEY = 'dashboard_news_feed_error';

    private const FRESH_TTL = 3600;
    private const LAST_GOOD_TTL = 1209600;
    private const ERROR_TTL = 600;
    private const TIMEOUT = 2.0;
    private const MAX_BYTES = 262144;
    private const MAX_DEPTH = 16;
    // Plain http is only for loopback hosts, so a developer can serve a fixture feed locally
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger,
        private string $feedUrl,
    ) {
    }

    /**
     * @return list<mixed>
     */
    public function getItems(): array
    {
        if (!$this->isAllowedFeedUrl($this->feedUrl)) {
            return [];
        }

        if ($this->cache->getItem($this->cacheKey(self::ERROR_CACHE_KEY))->isHit()) {
            return $this->getLastGoodItems();
        }

        $fresh = $this->cache->getItem($this->cacheKey(self::FRESH_CACHE_KEY));
        if ($fresh->isHit()) {
            /** @var list<mixed> $items */
            $items = $fresh->get();

            return $items;
        }

        try {
            $items = $this->fetch();
        } catch (\Throwable $e) {
            $this->logger->warning('Could not load the dashboard news feed', ['exception' => $e]);

            $this->cache->save($this->cache->getItem($this->cacheKey(self::ERROR_CACHE_KEY))->set(true)->expiresAfter(self::ERROR_TTL));

            return $this->getLastGoodItems();
        }

        $this->cache->save($fresh->set($items)->expiresAfter(self::FRESH_TTL));
        $this->cache->save($this->cache->getItem($this->cacheKey(self::LAST_GOOD_CACHE_KEY))->set($items)->expiresAfter(self::LAST_GOOD_TTL));

        return $items;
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

        $feed = json_decode($body, true, self::MAX_DEPTH, \JSON_THROW_ON_ERROR);
        if (!\is_array($feed) || ($feed['version'] ?? null) !== 1 || !\is_array($feed['items'] ?? null) || !array_is_list($feed['items'])) {
            throw DashboardNewsException::unsupportedFeed();
        }

        return $feed['items'];
    }

    /**
     * @return list<mixed>
     */
    private function getLastGoodItems(): array
    {
        $lastGood = $this->cache->getItem($this->cacheKey(self::LAST_GOOD_CACHE_KEY));
        if (!$lastGood->isHit()) {
            return [];
        }

        /** @var list<mixed> $items */
        $items = $lastGood->get();

        return $items;
    }

    // One set of entries per feed URL, so a changed URL never serves the feed of the old one
    private function cacheKey(string $name): string
    {
        return $name . '_' . Hasher::hash($this->feedUrl);
    }

    private function isAllowedFeedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);

        return $scheme === 'https' || ($scheme === 'http' && \in_array(strtolower($parts['host']), self::LOOPBACK_HOSTS, true));
    }
}
