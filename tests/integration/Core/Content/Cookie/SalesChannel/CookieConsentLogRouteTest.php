<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cookie\SalesChannel;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentAction;
use Shopware\Core\Content\Cookie\ConsentLog\DatabaseCookieConsentLogStorage;
use Shopware\Core\Content\Cookie\SalesChannel\CookieConsentLogPayload;
use Shopware\Core\Content\Cookie\SalesChannel\CookieConsentLogRoute;
use Shopware\Core\Content\Cookie\SalesChannel\CookieRoute;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the route against the real cookie configuration and the database storage. The
 * storage is wired by hand because logging is off in the default configuration.
 *
 * @internal
 */
#[Package('framework')]
class CookieConsentLogRouteTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private Connection $connection;

    private CookieConsentLogRoute $route;

    private SalesChannelContext $salesChannelContext;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);

        $storage = new DatabaseCookieConsentLogStorage($this->connection);
        $this->route = new CookieConsentLogRoute(
            static::getContainer()->get(CookieRoute::class),
            static fn () => $storage,
            new NativeClock(),
            static::createStub(RateLimiter::class),
            new ArrayAdapter(),
            new ExtensionDispatcher(new EventDispatcher()),
        );

        $this->salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
    }

    public function testLogPersistsDecisionAndConfigSnapshot(): void
    {
        $this->log(new CookieConsentLogPayload('visitor-a', CookieConsentAction::ACCEPT_ALL));

        $logs = $this->connection->fetchAllAssociative('SELECT * FROM `cookie_consent_log`');
        static::assertCount(1, $logs);
        static::assertSame('visitor-a', $logs[0]['consent_id']);
        static::assertSame('accept_all', $logs[0]['consent_action']);

        $groupDecisions = json_decode((string) $logs[0]['group_decisions'], true);
        static::assertIsArray($groupDecisions);
        static::assertSame(['accepted'], array_values(array_unique($groupDecisions)));

        // The banner snapshot exists for the hash the log entry references
        $snapshots = $this->connection->fetchAllAssociative('SELECT * FROM `cookie_consent_config_snapshot`');
        static::assertCount(1, $snapshots);
        static::assertSame($logs[0]['config_hash'], $snapshots[0]['config_hash']);
        static::assertJson((string) $snapshots[0]['cookie_groups']);

        // A second consent adds a log entry but no duplicate snapshot
        $this->log(new CookieConsentLogPayload('visitor-b', CookieConsentAction::ACCEPT_ALL));

        static::assertCount(2, $this->connection->fetchAllAssociative('SELECT * FROM `cookie_consent_log`'));
        static::assertCount(1, $this->connection->fetchAllAssociative('SELECT * FROM `cookie_consent_config_snapshot`'));
    }

    public function testAWithdrawalIsRecordedAsASecondDecisionOfTheSameVisitor(): void
    {
        $this->log(new CookieConsentLogPayload('visitor-a', CookieConsentAction::ACCEPT_ALL));
        // The visitor re-opens the banner and keeps only one of the two comfort cookies
        $this->log(new CookieConsentLogPayload('visitor-a', CookieConsentAction::ACCEPT_SELECTED, ['youtube-video']));

        $logs = $this->connection->fetchAllAssociative('SELECT * FROM `cookie_consent_log` ORDER BY `created_at`, `id`');
        static::assertCount(2, $logs);
        static::assertSame(['visitor-a', 'visitor-a'], array_column($logs, 'consent_id'));

        $consent = json_decode((string) $logs[0]['group_decisions'], true);
        $withdrawal = json_decode((string) $logs[1]['group_decisions'], true);
        static::assertIsArray($consent);
        static::assertIsArray($withdrawal);
        static::assertSame('accepted', $consent['cookie.groupComfortFeatures']);
        static::assertSame('partial', $withdrawal['cookie.groupComfortFeatures']);
        static::assertSame('["youtube-video"]', $logs[1]['accepted_cookies']);
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('storeApiRequestProvider')]
    public function testStoreApiRequest(array $server, string $body, int $expectedStatus): void
    {
        $accessKey = $this->connection->fetchOne(
            'SELECT `access_key` FROM `sales_channel` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)],
        );
        static::assertIsString($accessKey);

        $response = $this->storeApiRequest(['HTTP_' . PlatformRequest::HEADER_ACCESS_KEY => $accessKey, ...$server], $body);

        static::assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @return iterable<string, array{array<string, string>, string, int}>
     */
    public static function storeApiRequestProvider(): iterable
    {
        $json = ['CONTENT_TYPE' => 'application/json'];

        // Logging is off in the default configuration, the route still answers
        yield 'valid body' => [$json, '{"consentId": "visitor-a", "consentAction": "accept_all"}', Response::HTTP_NO_CONTENT];
        yield 'malformed JSON' => [$json, '{"consentId": "visitor-a"', Response::HTTP_BAD_REQUEST];
        yield 'content type other than JSON' => [
            ['CONTENT_TYPE' => 'text/plain'],
            '{"consentId": "visitor-a", "consentAction": "accept_all"}',
            Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
        ];
        yield 'missing consent id' => [$json, '{"consentAction": "accept_all"}', Response::HTTP_UNPROCESSABLE_ENTITY];
        yield 'consent id with forbidden characters' => [$json, '{"consentId": "a b/c", "consentAction": "accept_all"}', Response::HTTP_UNPROCESSABLE_ENTITY];
        yield 'unknown consent action' => [$json, '{"consentId": "visitor-a", "consentAction": "invalid"}', Response::HTTP_UNPROCESSABLE_ENTITY];
    }

    public function testStoreApiRequestWithoutAccessKeyIsRejected(): void
    {
        $response = $this->storeApiRequest(['CONTENT_TYPE' => 'application/json'], '{"consentId": "visitor-a", "consentAction": "accept_all"}');

        static::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    /**
     * @param array<string, string> $server
     */
    private function storeApiRequest(array $server, string $body): Response
    {
        $browser = KernelLifecycleManager::createBrowser(static::getKernel());
        $browser->request('POST', '/store-api/cookie-consent-log', [], [], ['HTTP_ACCEPT' => 'application/json', ...$server], $body);

        return $browser->getResponse();
    }

    private function log(CookieConsentLogPayload $payload): void
    {
        $response = $this->route->log($payload, new Request(), $this->salesChannelContext);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }
}
