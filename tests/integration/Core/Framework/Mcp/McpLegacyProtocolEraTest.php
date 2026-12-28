<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Server\Builder;
use Mcp\Server\Stateless\RequestMeta;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Kernel;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * `protocol_era: legacy` is the opt-out from the stateless era. The compiler pass turns it into
 * `withoutModernEra()` on the builder, which its unit test covers. This test proves the other half end to end:
 * a server built that way refuses a 2026-07-28 request on /api/_mcp.
 *
 * The shared test kernel runs on `auto`, so this test boots its own kernel and pins the Admin API builder to the
 * handshake era before anything builds the server, the same call the compiler pass adds for `legacy`.
 *
 * @internal
 */
#[Package('framework')]
class McpLegacyProtocolEraTest extends TestCase
{
    use AdminApiTestBehaviour;
    use KernelTestBehaviour;

    private static ?Kernel $legacyKernel = null;

    public static function tearDownAfterClass(): void
    {
        self::$legacyKernel?->shutdown();
        self::$legacyKernel = null;
    }

    protected function setUp(): void
    {
        if (self::$legacyKernel !== null) {
            return;
        }

        $kernel = KernelLifecycleManager::createKernel();
        $kernel->boot();

        $container = $kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);
        $builder = $container->get('mcp.server.admin.builder');
        \assert($builder instanceof Builder);
        $builder->withoutModernEra();

        self::$legacyKernel = $kernel;
    }

    public function testModernEraDiscoverIsRefusedOnTheLegacyEra(): void
    {
        \assert(self::$legacyKernel !== null);
        $browser = $this->createClient(self::$legacyKernel);

        $browser->request(
            'POST',
            '/api/_mcp',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
                'HTTP_MCP_PROTOCOL_VERSION' => ProtocolVersion::V2026_07_28->value,
                'HTTP_MCP_METHOD' => 'server/discover',
            ],
            json_encode([
                'jsonrpc' => '2.0',
                'method' => 'server/discover',
                'params' => ['_meta' => [
                    RequestMeta::PROTOCOL_VERSION => ProtocolVersion::V2026_07_28->value,
                    RequestMeta::CLIENT_CAPABILITIES => new \stdClass(),
                    RequestMeta::CLIENT_INFO => ['name' => 'mcp-legacy-protocol-era-test', 'version' => '1.0'],
                ]],
                'id' => 1,
            ], \JSON_THROW_ON_ERROR),
        );

        $response = $browser->getResponse();
        static::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($error);
        static::assertArrayNotHasKey('result', $error);
        $supported = $error['error']['data']['supported'] ?? null;
        static::assertIsArray($supported);
        static::assertContains(ProtocolVersion::V2025_06_18->value, $supported);
        static::assertNotContains(ProtocolVersion::V2026_07_28->value, $supported, 'the legacy era keeps the stateless era off');
    }
}
