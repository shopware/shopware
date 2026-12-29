<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\PromiseInterface;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Test\Integration\App\GuzzleHistoryCollector;
use Shopware\Core\Test\Integration\App\TestAppServer;

/**
 * @internal
 */
trait GuzzleTestClientBehaviour
{
    use IntegrationTestBehaviour;

    #[Before]
    #[After]
    public function resetHistory(): void
    {
        $historyCollector = static::getContainer()->get(GuzzleHistoryCollector::class);
        static::assertInstanceOf(GuzzleHistoryCollector::class, $historyCollector);
        $historyCollector->resetHistory();
        $mockHandler = static::getContainer()->get(MockHandler::class);
        static::assertInstanceOf(MockHandler::class, $mockHandler);
        $mockHandler->reset();
        $testServer = static::getContainer()->get(TestAppServer::class);
        static::assertInstanceOf(TestAppServer::class, $testServer);
        $testServer->reset();
    }

    public function getLastRequest(): ?RequestInterface
    {
        $mockHandler = static::getContainer()->get(MockHandler::class);
        static::assertInstanceOf(MockHandler::class, $mockHandler);

        return $mockHandler->getLastRequest();
    }

    public function getPastRequest(int $index): RequestInterface
    {
        $historyCollector = static::getContainer()->get(GuzzleHistoryCollector::class);
        static::assertInstanceOf(GuzzleHistoryCollector::class, $historyCollector);

        return $historyCollector->getHistory()[$index]['request'];
    }

    public function getRequestCount(): int
    {
        $historyCollector = static::getContainer()->get(GuzzleHistoryCollector::class);
        static::assertInstanceOf(GuzzleHistoryCollector::class, $historyCollector);

        return \count($historyCollector->getHistory());
    }

    public function appendNewResponse(ResponseInterface|\Exception|PromiseInterface $response): void
    {
        $mockHandler = static::getContainer()->get(MockHandler::class);
        static::assertInstanceOf(MockHandler::class, $mockHandler);
        $mockHandler->append($response);
    }

    /**
     * Lets the servers answer every request to their host for the rest of the test.
     *
     * @param array<string, FakeAppServer> $servers by host
     */
    public function serveApps(array $servers): void
    {
        $mockHandler = static::getContainer()->get(MockHandler::class);
        static::assertInstanceOf(MockHandler::class, $mockHandler);

        // the mock hands out each queued answer once, so this one queues itself again
        $answer = static function (RequestInterface $request) use (&$answer, $mockHandler, $servers): ResponseInterface {
            $mockHandler->append($answer);
            $host = $request->getUri()->getHost();
            static::assertArrayHasKey($host, $servers, \sprintf('No fake app server for the host "%s"', $host));

            return $servers[$host]->handle($request);
        };
        $mockHandler->append($answer);
    }

    public function didRegisterApp(): bool
    {
        $testServer = static::getContainer()->get(TestAppServer::class);
        static::assertInstanceOf(TestAppServer::class, $testServer);

        return $testServer->didRegister();
    }
}
