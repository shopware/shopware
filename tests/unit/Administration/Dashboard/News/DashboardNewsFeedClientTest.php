<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Administration\Dashboard\News;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Administration\Dashboard\News\DashboardNewsFeedClient;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DashboardNewsFeedClient::class)]
class DashboardNewsFeedClientTest extends TestCase
{
    private const URL = 'https://feed.example.com/news.json';

    private int $requests = 0;

    public function testReturnsTheItemsOfTheFeed(): void
    {
        $client = $this->createClient($this->respondWith($this->createFeedResponse([['id' => 'a'], ['id' => 'b']])));

        static::assertSame([['id' => 'a'], ['id' => 'b']], $client->getItems());
        static::assertSame(1, $this->requests);
    }

    public function testDeeplyNestedUnknownKeyDoesNotLoseTheFeed(): void
    {
        $items = [['id' => 'a', 'addedLater' => json_decode(str_repeat('[', 100) . str_repeat(']', 100))], ['id' => 'b']];

        static::assertSame($items, $this->createClient($this->respondWith($this->createFeedResponse($items)))->getItems());
    }

    public function testRequestsTheFeedWithTimeoutAndWithoutRedirects(): void
    {
        $options = [];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $requestOptions) use (&$options): MockResponse {
            $options = $requestOptions;

            return $this->createFeedResponse([]);
        });

        $this->createClient($httpClient)->getItems();

        static::assertSame(2.0, $options['timeout']);
        static::assertSame(2.0, $options['max_duration']);
        static::assertSame(0, $options['max_redirects']);
    }

    public function testServesTheFreshCopyForOneHour(): void
    {
        $clock = new MockClock();
        $client = $this->createClient($this->respondWith($this->createFeedResponse([['id' => 'a']])), new ArrayAdapter(clock: $clock));

        $client->getItems();
        $clock->sleep(3599);
        static::assertSame([['id' => 'a']], $client->getItems());
        static::assertSame(1, $this->requests);

        $clock->sleep(2);
        $client->getItems();
        static::assertSame(2, $this->requests);
    }

    #[DataProvider('failureProvider')]
    public function testFailureWithoutCopyReturnsNothingAndLogsAWarning(MockResponse|\Closure $response): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $client = $this->createClient($this->respondWith($response), logger: $logger);

        static::assertSame([], $client->getItems());
    }

    #[DataProvider('failureProvider')]
    public function testFailureReturnsTheLastGoodCopyForFourteenDays(MockResponse|\Closure $response): void
    {
        $clock = new MockClock();
        $cache = new ArrayAdapter(clock: $clock);
        $good = $this->createClient($this->respondWith($this->createFeedResponse([['id' => 'a']])), $cache);
        static::assertSame([['id' => 'a']], $good->getItems());

        $clock->sleep(14 * 86400 - 1);
        $failing = $this->createClient($this->respondWith($response), $cache);

        static::assertSame([['id' => 'a']], $failing->getItems());
        static::assertSame(2, $this->requests);

        $clock->sleep(2);
        static::assertSame([], $failing->getItems());
    }

    public function testErrorMarkerPausesRequestsForTenMinutes(): void
    {
        $clock = new MockClock();
        $client = $this->createClient($this->respondWith(new MockResponse('', ['http_code' => 500])), new ArrayAdapter(clock: $clock));

        $client->getItems();
        $clock->sleep(599);
        $client->getItems();
        static::assertSame(1, $this->requests);

        $clock->sleep(2);
        $client->getItems();
        static::assertSame(2, $this->requests);
    }

    public function testErrorMarkerReturnsTheLastGoodCopyWithoutARequest(): void
    {
        $clock = new MockClock();
        $cache = new ArrayAdapter(clock: $clock);
        $this->createClient($this->respondWith($this->createFeedResponse([['id' => 'a']])), $cache)->getItems();
        $clock->sleep(3601);
        $this->createClient($this->respondWith(new MockResponse('', ['http_code' => 500])), $cache)->getItems();

        $client = $this->createClient($this->respondWith($this->createFeedResponse([['id' => 'b']])), $cache);

        static::assertSame([['id' => 'a']], $client->getItems());
        static::assertSame(2, $this->requests);
    }

    public function testChangedUrlDoesNotUseTheCacheOfTheOldUrl(): void
    {
        $cache = new ArrayAdapter();
        $this->createClient($this->respondWith($this->createFeedResponse([['id' => 'a']])), $cache)->getItems();

        $client = $this->createClient($this->respondWith(new MockResponse('', ['http_code' => 500])), $cache, url: 'https://feed.example.com/other.json');

        static::assertSame([], $client->getItems());
        static::assertSame(2, $this->requests);
    }

    #[DataProvider('forbiddenUrlProvider')]
    public function testForbiddenUrlSendsNoRequest(string $url): void
    {
        $client = $this->createClient($this->respondWith($this->createFeedResponse([])), url: $url);

        static::assertSame([], $client->getItems());
        static::assertSame(0, $this->requests);
    }

    #[DataProvider('loopbackUrlProvider')]
    public function testPlainHttpIsAllowedForLoopbackHosts(string $url): void
    {
        $client = $this->createClient($this->respondWith($this->createFeedResponse([['id' => 'a']])), url: $url);

        static::assertSame([['id' => 'a']], $client->getItems());
        static::assertSame(1, $this->requests);
    }

    /**
     * @return iterable<string, array{MockResponse|\Closure}>
     */
    public static function failureProvider(): iterable
    {
        yield 'http error with a valid feed' => [new MockResponse('{"version":1,"items":[]}', ['http_code' => 500])];
        yield 'redirect with a valid feed' => [new MockResponse('{"version":1,"items":[]}', ['http_code' => 302, 'response_headers' => ['Location' => 'http://feed.example.com/news.json']])];
        yield 'timeout' => [static fn (): never => throw new TransportException('Timeout')];
        yield 'bad json' => [new MockResponse('{not json')];
        yield 'json string' => [new MockResponse('"feed"')];
        yield 'unsupported version' => [new MockResponse((string) json_encode(['version' => 2, 'items' => []]))];
        yield 'items missing' => [new MockResponse((string) json_encode(['version' => 1]))];
        yield 'items are an object' => [new MockResponse((string) json_encode(['version' => 1, 'items' => ['first' => ['id' => 'b']]]))];
        yield 'valid feed over the size limit' => [new MockResponse(str_pad('{"version":1,"items":[]}', 262145))];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenUrlProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'http' => ['http://feed.example.com/news.json'];
        yield 'http with loopback in the path' => ['http://feed.example.com/localhost'];
        yield 'http with loopback as prefix of the host' => ['http://localhost.example.com/news.json'];
        yield 'ftp' => ['ftp://localhost/news.json'];
        yield 'no scheme' => ['feed.example.com/news.json'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loopbackUrlProvider(): iterable
    {
        yield 'localhost' => ['http://localhost:8099/news.json'];
        yield 'ipv4' => ['http://127.0.0.1:8099/news.json'];
        yield 'ipv6' => ['http://[::1]:8099/news.json'];
        yield 'upper case' => ['HTTP://LOCALHOST:8099/news.json'];
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function createFeedResponse(array $items): MockResponse
    {
        return new MockResponse((string) json_encode(['version' => 1, 'items' => $items]));
    }

    private function respondWith(MockResponse|\Closure $response): MockHttpClient
    {
        return new MockHttpClient(function () use ($response): MockResponse {
            ++$this->requests;

            if ($response instanceof \Closure) {
                return $response();
            }

            return $response;
        });
    }

    private function createClient(
        MockHttpClient $httpClient,
        ?ArrayAdapter $cache = null,
        ?LoggerInterface $logger = null,
        string $url = self::URL,
    ): DashboardNewsFeedClient {
        return new DashboardNewsFeedClient($httpClient, $cache ?? new ArrayAdapter(), $logger ?? new NullLogger(), $url);
    }
}
