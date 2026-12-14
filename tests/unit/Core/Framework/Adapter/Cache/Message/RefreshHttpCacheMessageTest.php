<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Cache\Message;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\Message\RefreshHttpCacheMessage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Assert\Serialization;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RefreshHttpCacheMessage::class)]
class RefreshHttpCacheMessageTest extends TestCase
{
    /**
     * Examples of server keys that don't come from the request, which the allowlist has to drop.
     * Taken from system:setup and the credential-bearing DSNs and URLs Shopware reads. Not a complete list.
     */
    private const NON_REQUEST_SERVER_KEYS = [
        'ADMIN_OPENSEARCH_URL',
        'APP_ENV',
        'APP_SECRET',
        'APP_URL',
        'BLUE_GREEN_DEPLOYMENT',
        'COMPOSER_HOME',
        'DATABASE_REPLICA_0_URL',
        'DATABASE_SSL_CA',
        'DATABASE_SSL_CERT',
        'DATABASE_SSL_DONT_VERIFY_SERVER_CERT',
        'DATABASE_SSL_KEY',
        'DATABASE_URL',
        'INSTANCE_ID',
        'LOCK_DSN',
        'MAILER_DSN',
        'MESSENGER_TRANSPORT_DSN',
        'MESSENGER_TRANSPORT_FAILURE_DSN',
        'MESSENGER_TRANSPORT_LOW_PRIORITY_DSN',
        'OPENSEARCH_URL',
        'PRODUCT_ANALYTICS_GATEWAY_URL',
        'SERVICE_REGISTRY_URL',
        'SHOPWARE_ADMIN_ES_ENABLED',
        'SHOPWARE_ADMIN_ES_INDEX_PREFIX',
        'SHOPWARE_ADMIN_ES_REFRESH_INDICES',
        'SHOPWARE_CACHE_ID',
        'SHOPWARE_CDN_STRATEGY_DEFAULT',
        'SHOPWARE_ES_ENABLED',
        'SHOPWARE_ES_INDEX_PREFIX',
        'SHOPWARE_ES_INDEXING_ENABLED',
        'SHOPWARE_HTTP_CACHE_ENABLED',
        'SHOPWARE_HTTP_DEFAULT_TTL',
    ];

    public function testQueryBodyAndContentHeadersSurviveSerialization(): void
    {
        $content = '{"limit":2}';
        $request = Request::create('https://shop.example/store-api/search', 'QUERY', server: [
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string) \strlen($content),
        ], content: $content);

        $message = Serialization::assertRoundTrip(RefreshHttpCacheMessage::fromRequest('lock-key', $request, 'session'));

        static::assertSame('QUERY', $message->server['REQUEST_METHOD']);
        static::assertSame('application/json', $message->server['CONTENT_TYPE']);
        static::assertSame((string) \strlen($content), $message->server['CONTENT_LENGTH']);
        static::assertSame($content, $message->content);
    }

    public function testMessagesQueuedBeforeQuerySupportHaveAnEmptyBody(): void
    {
        $message = new RefreshHttpCacheMessage('lock-key');
        unset($message->content);
        unset($message->request);

        $restored = Serialization::assertRoundTrip($message);

        static::assertSame('', $restored->content);
        static::assertSame([], $restored->request);
    }

    public function testFromRequestKeepsOnlyWhatIsNeededToRebuildTheRequest(): void
    {
        $leakedValue = 'leaked-environment-value';
        $keptServer = [
            'HTTP_HOST' => 'shop.example',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTPS' => 'on',
            'REQUEST_URI' => '/detail/1',
            'REQUEST_METHOD' => 'GET',
            'SCRIPT_NAME' => '/index.php',
            'REMOTE_ADDR' => '10.0.0.1',
        ];
        $droppedServer = [
            ...array_fill_keys(self::NON_REQUEST_SERVER_KEYS, $leakedValue),
            // environment variables that look like headers, from the process environment and from a .env file
            'HTTP_PROXY' => $leakedValue,
            'HTTP_DOTENV_PROXY' => $leakedValue,
            'SYMFONY_DOTENV_VARS' => 'APP_SECRET,HTTP_DOTENV_PROXY',
            // credentials sent with the request, e.g. basic auth in front of a staging shop, and the session id
            'HTTP_AUTHORIZATION' => 'Basic ' . $leakedValue,
            'HTTP_PROXY_AUTHORIZATION' => 'Basic ' . $leakedValue,
            'HTTP_COOKIE' => PlatformRequest::FALLBACK_SESSION_NAME . '=' . $leakedValue . '; sw-cache-hash=context-hash',
        ];
        $request = new Request(
            query: ['page' => '2'],
            attributes: ['_route' => 'frontend.detail.page'],
            cookies: [
                PlatformRequest::FALLBACK_SESSION_NAME => $leakedValue,
                'sw-cache-hash' => 'context-hash',
            ],
            server: [...$keptServer, ...$droppedServer],
        );

        $message = RefreshHttpCacheMessage::fromRequest('lock-key', $request, PlatformRequest::FALLBACK_SESSION_NAME);

        static::assertSame('lock-key', $message->lockKey);
        static::assertSame(['page' => '2'], $message->query);
        static::assertSame(['_route' => 'frontend.detail.page'], $message->attributes);
        static::assertSame(['sw-cache-hash' => 'context-hash'], $message->cookies);
        static::assertSame($keptServer, $message->server);
        static::assertSame(Request::getTrustedProxies(), $message->trustedIps);
        static::assertSame(Request::getTrustedHeaderSet(), $message->trustedHeaderSet);
        static::assertSame('', $message->content);
        static::assertStringNotContainsString($leakedValue, serialize($message));
    }
}
