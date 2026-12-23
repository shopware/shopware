<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\RateLimit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Mcp\RateLimit\McpRateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimiterFactory;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the shipped MCP limits through a real limiter, so the policy is covered and not only the key
 * McpRateLimiter derives.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpRateLimiter::class)]
class McpRateLimiterPolicyTest extends TestCase
{
    private const SHIPPED_CONFIG = __DIR__ . '/../../../../../../src/Core/Framework/Resources/config/packages/shopware.yaml';

    /**
     * @return iterable<string, array{string, \Closure(McpRateLimiter, Request): void, \Closure(): Request}>
     */
    public static function endpointProvider(): iterable
    {
        yield 'Admin API' => [
            RateLimiter::MCP_ADMIN_API,
            static fn (McpRateLimiter $limiter, Request $request) => $limiter->enforceForAdminApi($request),
            static function (): Request {
                $request = new Request();
                $request->attributes->set(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID, 'SWIAINTEGRATIONPOLICYTEST000');

                return $request;
            },
        ];

        yield 'Store API' => [
            RateLimiter::MCP_STORE_API,
            static fn (McpRateLimiter $limiter, Request $request) => $limiter->enforceForStoreApi($request),
            static fn (): Request => new Request(server: ['REMOTE_ADDR' => '192.0.2.1']),
        ];
    }

    /**
     * @param \Closure(McpRateLimiter, Request): void $enforce
     * @param \Closure(): Request $request
     */
    #[DataProvider('endpointProvider')]
    public function testTheShippedLimitIsEnforcedByASlidingWindow(string $route, \Closure $enforce, \Closure $request): void
    {
        /** @var array{shopware: array{api: array{rate_limiter: array<string, array{enabled: bool, policy: string, limit: int, interval: string}>}}} $shipped */
        $shipped = Yaml::parseFile(self::SHIPPED_CONFIG);
        $config = $shipped['shopware']['api']['rate_limiter'][$route];

        static::assertSame(
            'sliding_window',
            $config['policy'],
            'time_backoff is a lockout for repeated attempts: a busy client gets one request per interval after the first limit.',
        );
        static::assertGreaterThan(0, $config['limit']);
        static::assertSame($config['limit'], $this->countAcceptedUntilThrottled($this->createLimiter($route, $config), $enforce, $request, $config['limit']));
    }

    /**
     * @param array{enabled: bool, policy: string, limit: int, interval: string} $config
     */
    private function createLimiter(string $route, array $config): McpRateLimiter
    {
        $rateLimiter = new RateLimiter();
        // The test environment disables rate limiting, the shipped limits are enabled.
        $rateLimiter->registerLimiterFactory($route, new RateLimiterFactory(
            [...$config, 'id' => $route, 'enabled' => true],
            new InMemoryStorage(),
            static::createStub(SystemConfigService::class),
            new MockClock(),
        ));

        return new McpRateLimiter($rateLimiter);
    }

    /**
     * @param \Closure(McpRateLimiter, Request): void $enforce
     * @param \Closure(): Request $request
     */
    private function countAcceptedUntilThrottled(McpRateLimiter $limiter, \Closure $enforce, \Closure $request, int $limit): int
    {
        $accepted = 0;

        try {
            while ($accepted <= $limit) {
                $enforce($limiter, $request());
                ++$accepted;
            }
        } catch (McpException) {
        }

        return $accepted;
    }
}
