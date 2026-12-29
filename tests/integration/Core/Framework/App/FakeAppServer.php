<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\App\TestAppServer;

/**
 * Knows only the shops that registered with it, and rejects every request that is not signed with their secret.
 *
 * @internal
 */
#[Package('framework')]
class FakeAppServer
{
    public int $registerStatus = 200;

    public int $confirmStatus = 200;

    public string $apiKey = '';

    public string $secretKey = '';

    public bool $active = false;

    /**
     * @var list<string>
     */
    public array $events = [];

    private string $pendingSecret = '';

    private ?string $secret = null;

    public function __construct(private readonly string $appName)
    {
    }

    public function handle(RequestInterface $request): ResponseInterface
    {
        return match (true) {
            $request->hasHeader('shopware-app-signature') => $this->register($request),
            $request->getUri()->getPath() === '/confirm' => $this->confirm($request),
            default => $this->receiveWebhook($request),
        };
    }

    private function register(RequestInterface $request): ResponseInterface
    {
        if ($this->registerStatus !== 200) {
            return new Response($this->registerStatus);
        }

        $query = $request->getUri()->getQuery();
        if (!$this->isSigned($request, 'shopware-app-signature', $query, TestAppServer::TEST_SETUP_SECRET)) {
            return new Response(401);
        }
        if ($this->secret !== null && !$this->isSigned($request, 'shopware-shop-signature', $query, $this->secret)) {
            return new Response(401);
        }

        parse_str($query, $shop);
        TestCase::assertIsString($shop['shop-id']);
        TestCase::assertIsString($shop['shop-url']);
        $this->pendingSecret = Uuid::randomHex();

        return new Response(200, [], json_encode([
            'proof' => hash_hmac('sha256', $shop['shop-id'] . $shop['shop-url'] . $this->appName, TestAppServer::TEST_SETUP_SECRET),
            'secret' => $this->pendingSecret,
            'confirmation_url' => (string) $request->getUri()->withPath('/confirm')->withQuery(''),
        ], \JSON_THROW_ON_ERROR));
    }

    private function confirm(RequestInterface $request): ResponseInterface
    {
        $body = (string) $request->getBody();
        if (!$this->isSigned($request, 'shopware-shop-signature', $body, $this->pendingSecret)) {
            return new Response(401);
        }

        $credentials = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        $this->secret = $this->pendingSecret;
        $this->apiKey = $credentials['apiKey'];
        $this->secretKey = $credentials['secretKey'];

        return new Response($this->confirmStatus);
    }

    private function receiveWebhook(RequestInterface $request): ResponseInterface
    {
        $body = (string) $request->getBody();
        if ($this->secret === null || !$this->isSigned($request, 'shopware-shop-signature', $body, $this->secret)) {
            return new Response(401);
        }

        $event = json_decode($body, true, 512, \JSON_THROW_ON_ERROR)['data']['event'];
        $this->events[] = $event;
        $this->active = match ($event) {
            'app.activated' => true,
            'app.deactivated' => false,
            default => $this->active,
        };

        return new Response(200);
    }

    private function isSigned(RequestInterface $request, string $header, string $payload, string $secret): bool
    {
        return hash_equals(hash_hmac('sha256', $payload, $secret), $request->getHeaderLine($header));
    }
}
