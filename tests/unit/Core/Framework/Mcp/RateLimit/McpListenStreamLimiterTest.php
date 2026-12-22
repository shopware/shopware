<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\RateLimit;

use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Server\Stateless\RequestMeta;
use Mcp\Server\Stateless\StatelessProtocol;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\RateLimit\McpListenStreamLimiter;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpListenStreamLimiter::class)]
class McpListenStreamLimiterTest extends TestCase
{
    private const USER_A = 'a0000000000000000000000000000000';
    private const USER_B = 'b0000000000000000000000000000000';

    private McpListenStreamLimiter $limiter;

    protected function setUp(): void
    {
        $this->limiter = new McpListenStreamLimiter(new LockFactory(new InMemoryStore()), 2);
    }

    public function testAStreamOverTheCapIsRefusedBeforeItOpens(): void
    {
        $open = [$this->openStream(self::USER_A), $this->openStream(self::USER_A)];

        $handled = false;
        $response = $this->limiter->limit($this->listenRequest(self::USER_A), static function () use (&$handled): Response {
            $handled = true;

            return new Response();
        });

        static::assertFalse($handled, 'a refused stream must not reach the MCP server');
        static::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        static::assertSame((string) McpListenStreamLimiter::RETRY_AFTER, $response->headers->get('Retry-After'));

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame('listen-1', $body['id']);
        static::assertSame(Error::SERVER_ERROR, $body['error']['code']);
        static::assertStringContainsString('at most 2', $body['error']['message']);
        static::assertCount(2, $open);
    }

    public function testAStreamThatIsNeverSentFreesItsSlotWithTheResponse(): void
    {
        $this->openStream(self::USER_A);
        $this->openStream(self::USER_A);

        // The lock is released when the dropped response takes it along.
        $open = [$this->openStream(self::USER_A), $this->openStream(self::USER_A)];
        static::assertCount(2, $open);
    }

    public function testEachPrincipalHasItsOwnSlots(): void
    {
        $open = [$this->openStream(self::USER_A), $this->openStream(self::USER_A)];

        $this->openStream(self::USER_B);
        static::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $this->limiter->limit($this->listenRequest(self::USER_A), static fn (): Response => new Response())->getStatusCode());
        static::assertCount(2, $open);
    }

    public function testASentStreamFreesItsSlot(): void
    {
        $first = $this->openStream(self::USER_A);
        $second = $this->openStream(self::USER_A);

        ob_start();
        $first->sendContent();
        static::assertSame('stream', ob_get_clean());

        $this->openStream(self::USER_A);
        static::assertNotSame($first, $second);
    }

    public function testAnAnswerThatIsNoStreamHoldsNoSlot(): void
    {
        $open = $this->openStream(self::USER_A);

        for ($i = 0; $i < 3; ++$i) {
            $response = $this->limiter->limit($this->listenRequest(self::USER_A), static fn (): Response => new Response('error'));
            static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        }

        static::assertNotNull($open->getCallback());
    }

    public function testAFailingStreamFreesItsSlot(): void
    {
        $open = $this->openStream(self::USER_A);

        for ($i = 0; $i < 3; ++$i) {
            try {
                $this->limiter->limit($this->listenRequest(self::USER_A), static fn (): Response => throw new \RuntimeException('failed'));
                static::fail('the exception must be rethrown');
            } catch (\RuntimeException $e) {
                static::assertSame('failed', $e->getMessage());
            }
        }

        $this->openStream(self::USER_A);
        static::assertNotNull($open->getCallback());
    }

    public function testOtherRequestsAreNotCounted(): void
    {
        $open = [$this->openStream(self::USER_A), $this->openStream(self::USER_A)];

        $toolsList = $this->listenRequest(self::USER_A, 'tools/list');
        static::assertSame('handled', $this->limiter->limit($toolsList, static fn (): Response => new Response('handled'))->getContent());

        // Without the stateless protocol version, the method is no listen stream of the stateless era.
        $legacyListen = Request::create('/api/_mcp', 'POST', [], [], [], [], (string) json_encode(['jsonrpc' => '2.0', 'method' => StatelessProtocol::LISTEN_METHOD, 'id' => 1]));
        $legacyListen->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_USER_ID, self::USER_A);
        static::assertSame('handled', $this->limiter->limit($legacyListen, static fn (): Response => new Response('handled'))->getContent());
        static::assertCount(2, $open);
    }

    /**
     * Opens a stream within the cap; it holds its slot as long as the returned response lives.
     */
    private function openStream(string $userId): StreamedResponse
    {
        $response = $this->limiter->limit(
            $this->listenRequest($userId),
            static fn (): Response => new StreamedResponse(static function (): void {
                echo 'stream';
            }),
        );
        static::assertInstanceOf(StreamedResponse::class, $response);

        return $response;
    }

    private function listenRequest(string $userId, string $method = StatelessProtocol::LISTEN_METHOD): Request
    {
        $body = [
            'jsonrpc' => '2.0',
            'id' => 'listen-1',
            'method' => $method,
            'params' => [
                'notifications' => ['toolsListChanged' => true],
                '_meta' => [
                    RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value,
                    RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
                    RequestMeta::CLIENT_INFO => ['name' => 'test', 'version' => '1.0'],
                ],
            ],
        ];

        $request = Request::create('/api/_mcp', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_MCP_PROTOCOL_VERSION' => ProtocolVersion::V2026_07_28->value,
            'HTTP_MCP_METHOD' => $method,
        ], (string) json_encode($body));
        $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_USER_ID, $userId);

        return $request;
    }
}
