<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoException;
use Doctrine\DBAL\Exception\ConnectionException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\McpToolAttributeReader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Storefront\Mcp\Tool\ThemeConfigTool;
use Shopware\Storefront\Theme\Exception\ThemeCompileException;
use Shopware\Storefront\Theme\ThemeService;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeConfigTool::class)]
class ThemeConfigToolTest extends TestCase
{
    public function testDeclaresExplicitThemeGroup(): void
    {
        // Without an explicit #[McpToolGroup] the group is derived from the tool-name
        // prefix (McpToolAnalysisCompilerPass), which for "shopware-theme-config" would
        // produce the accidental "shopware" toolset. Guard the intended "theme" group.
        $group = McpToolAttributeReader::resolveInfo(ThemeConfigTool::class, McpToolGroup::class, ['group']);

        static::assertNotNull($group);
        static::assertSame('theme', $group['group']);
    }

    public function testGetReturnsThemeConfig(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $expectedConfig = ['sw-color-brand-primary' => ['value' => '#ff0000']];

        $themeService = $this->createMock(ThemeService::class);
        $themeService->expects($this->once())
            ->method('getPlainThemeConfiguration')
            ->with($themeId)
            ->willReturn($expectedConfig);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            $this->errorMapper(),
        );

        $output = $tool($salesChannelId, 'get');

        static::assertFalse($output->isError());
        static::assertSame($themeId, $output->data['themeId']);
        static::assertSame($expectedConfig, $output->data['config']);
    }

    public function testUpdateDryRunReturnsPreview(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();

        $themeService = $this->createMock(ThemeService::class);
        $themeService->expects($this->never())->method('updateTheme');

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read', 'theme:update']));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            $this->errorMapper(),
        );

        $config = json_encode(['sw-color-brand-primary' => ['value' => '#0000ff']], \JSON_THROW_ON_ERROR);
        $output = $tool($salesChannelId, 'update', $config, true);

        static::assertFalse($output->isError());
        static::assertTrue($output->meta['dryRun']);
        static::assertSame($themeId, $output->data['themeId']);
    }

    public function testUpdateCommitCallsThemeService(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $configValues = ['sw-color-brand-primary' => ['value' => '#0000ff']];

        $themeService = $this->createMock(ThemeService::class);
        $themeService->expects($this->once())
            ->method('updateTheme')
            ->with($themeId, $configValues, null);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read', 'theme:update']));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            $this->errorMapper(),
        );

        $config = json_encode($configValues, \JSON_THROW_ON_ERROR);
        $output = $tool($salesChannelId, 'update', $config, false);

        static::assertFalse($output->isError());
        static::assertFalse($output->meta['dryRun']);
        static::assertSame(['sw-color-brand-primary'], $output->data['updatedKeys']);
    }

    public function testResolvesSalesChannelByName(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $expectedConfig = ['sw-color-brand-primary' => ['value' => '#ff0000']];

        $themeService = $this->createMock(ThemeService::class);
        $themeService->expects($this->once())
            ->method('getPlainThemeConfiguration')
            ->with($themeId)
            ->willReturn($expectedConfig);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            $this->errorMapper(),
        );

        $output = $tool('Storefront', 'get');

        static::assertFalse($output->isError());
        static::assertSame($themeId, $output->data['themeId']);
        static::assertSame($expectedConfig, $output->data['config']);
    }

    /**
     * Regression guard: before this, a non-UUID input made Uuid::fromHexToBytes() throw out of
     * __invoke(), which the MCP SDK turned into an opaque JSON-RPC -32603 for the client.
     */
    public function testNonUuidInputReturnsCleanErrorInsteadOfThrowing(): void
    {
        $lookupParams = [];

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection(false, [], ['Storefront'], $lookupParams),
            $this->errorMapper(),
        );

        $output = $tool('not-a-uuid', 'get');

        static::assertTrue($output->isError());
        static::assertStringContainsString('not-a-uuid', $output->error->message);
        // The input never reaches Uuid::fromHexToBytes(); it is bound as a name only.
        static::assertNull($lookupParams['id']);
    }

    public function testUnknownSalesChannelNameListsAvailableNames(): void
    {
        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection(false, [], ['Storefront', 'Headless']),
            $this->errorMapper(),
        );

        $output = $tool('Storfront', 'get');

        static::assertTrue($output->isError());
        static::assertStringContainsString('not found', $output->error->message);
        static::assertStringContainsString('"Storefront"', $output->error->message);
        static::assertStringContainsString('"Headless"', $output->error->message);
    }

    public function testAmbiguousSalesChannelNameReturnsError(): void
    {
        $firstId = Uuid::randomHex();
        $secondId = Uuid::randomHex();

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection(false, [$firstId, $secondId]),
            $this->errorMapper(),
        );

        $output = $tool('Storefront', 'get');

        static::assertTrue($output->isError());
        static::assertStringContainsString('ambiguous', $output->error->message);
        static::assertStringContainsString($firstId, $output->error->message);
        static::assertStringContainsString($secondId, $output->error->message);
    }

    public function testUppercaseUuidIsAccepted(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $lookupParams = [];

        $themeService = $this->createMock(ThemeService::class);
        $themeService->expects($this->once())
            ->method('getPlainThemeConfiguration')
            ->with($themeId)
            ->willReturn([]);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId], [], $lookupParams),
            $this->errorMapper(),
        );

        $output = $tool(strtoupper($salesChannelId), 'get');

        static::assertFalse($output->isError());
        static::assertSame($themeId, $output->data['themeId']);
        // Uuid::isValid() only matches lowercase hex, so without the lowercasing the uppercase
        // input would never be bound as an ID.
        static::assertSame(Uuid::fromHexToBytes($salesChannelId), $lookupParams['id']);
    }

    public function testUnknownSalesChannelUuidReturnsError(): void
    {
        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection(false, [], ['Storefront']),
            $this->errorMapper(),
        );

        $output = $tool(Uuid::randomHex(), 'get');

        static::assertTrue($output->isError());
        static::assertStringContainsString('not found', $output->error->message);
        static::assertStringNotContainsString('No theme assigned', $output->error->message);
    }

    /**
     * Infrastructure failures are not business errors. Per the McpToolResponse contract they must
     * propagate so they get logged server-side, rather than putting driver or schema details from
     * the exception message into a response any caller with theme:read can read.
     */
    public function testDatabaseFailurePropagatesInsteadOfLeakingDetails(): void
    {
        $failure = new \RuntimeException('SQLSTATE[HY000] host db-01 refused');

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willThrowException($failure);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $connection,
            $this->errorMapper(),
        );

        $this->expectExceptionObject($failure);

        $tool(Uuid::randomHex(), 'get');
    }

    public function testUuidShapedNameIsResolved(): void
    {
        $themeId = Uuid::randomHex();
        $uuidShapedName = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $lookupParams = [];

        $themeService = $this->createMock(ThemeService::class);
        $themeService->expects($this->once())
            ->method('getPlainThemeConfiguration')
            ->with($themeId)
            ->willReturn([]);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId], [], $lookupParams),
            $this->errorMapper(),
        );

        $output = $tool($uuidShapedName, 'get');

        static::assertFalse($output->isError());
        static::assertSame($themeId, $output->data['themeId']);
        // Both candidates are bound in the same lookup, so a UUID that matches no ID cannot
        // shadow a channel carrying it as a name.
        static::assertSame(Uuid::fromHexToBytes($uuidShapedName), $lookupParams['id']);
        static::assertSame($uuidShapedName, $lookupParams['name']);
    }

    public function testErrorReportsNoneWhenShopHasNoSalesChannels(): void
    {
        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection(false),
            $this->errorMapper(),
        );

        $output = $tool('Storefront', 'get');

        static::assertTrue($output->isError());
        static::assertStringContainsString('Available sales channels: none.', $output->error->message);
    }

    public function testAvailableNamesAreTruncated(): void
    {
        $names = array_map(static fn (int $i): string => 'Channel ' . $i, range(1, 25));

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection(false, [], $names),
            $this->errorMapper(),
        );

        $output = $tool('Unknown', 'get');

        static::assertTrue($output->isError());
        static::assertStringContainsString('"Channel 20"', $output->error->message);
        static::assertStringNotContainsString('"Channel 21"', $output->error->message);
        static::assertStringContainsString('and 5 more', $output->error->message);
    }

    public function testNoThemeReturnsError(): void
    {
        $salesChannelId = Uuid::randomHex();

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection(false, [$salesChannelId]),
            $this->errorMapper(),
        );

        $output = $tool($salesChannelId, 'get');

        static::assertTrue($output->isError());
        static::assertStringContainsString('No theme assigned', $output->error->message);
    }

    public function testSurroundingWhitespaceIsTrimmed(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $lookupParams = [];

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId], [], $lookupParams),
            $this->errorMapper(),
        );

        $output = $tool('  Storefront  ', 'get');

        static::assertFalse($output->isError());
        static::assertSame('Storefront', $lookupParams['name']);
    }

    public function testUnknownActionReturnsError(): void
    {
        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            static::createStub(McpContextProvider::class),
            static::createStub(Connection::class),
            $this->errorMapper(),
        );

        $output = $tool(Uuid::randomHex(), 'delete');

        static::assertTrue($output->isError());
        static::assertStringContainsString('Unknown action', $output->error->message);
    }

    public function testGetExceptionReturnsError(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();

        $themeService = static::createStub(ThemeService::class);
        $themeService->method('getPlainThemeConfiguration')
            ->willThrowException(new ThemeCompileException('Storefront', 'Theme config broken'));

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read']));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            $this->errorMapper(),
        );

        $output = $tool($salesChannelId, 'get');

        static::assertTrue($output->isError());
        static::assertStringContainsString('Theme config broken', $output->error->message);
    }

    public function testUpdateWithEmptyConfigReturnsError(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read', 'theme:update']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            $this->errorMapper(),
        );

        $output = $tool($salesChannelId, 'update', '{}', false);

        static::assertTrue($output->isError());
        static::assertStringContainsString('non-empty JSON', $output->error->message);
    }

    public function testUpdateExceptionReturnsError(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();

        $themeService = static::createStub(ThemeService::class);
        $themeService->method('updateTheme')
            ->willThrowException(new ThemeCompileException('Storefront', 'Compilation failed'));

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read', 'theme:update']));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            $this->errorMapper(),
        );

        $config = json_encode(['sw-color-brand-primary' => ['value' => '#ff0000']], \JSON_THROW_ON_ERROR);
        $output = $tool($salesChannelId, 'update', $config, false);

        static::assertTrue($output->isError());
        static::assertStringContainsString('Compilation failed', $output->error->message);
    }

    public function testADatabaseFailureOfTheUpdateIsCodedWithoutItsSqlMessage(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();

        $themeService = static::createStub(ThemeService::class);
        $themeService->method('updateTheme')
            ->willThrowException(new ConnectionException(new PdoException('SQLSTATE[HY000] [2002] Connection refused to db.internal:3306', 'HY000', 2002), null));

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read', 'theme:update']));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(static::anything(), static::callback(
            static fn (array $context): bool => $context['name'] === 'shopware-theme-config' && $context['exception'] instanceof ConnectionException,
        ));

        $tool = new ThemeConfigTool(
            $themeService,
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            new McpToolErrorMapper($logger, static::createStub(DefinitionInstanceRegistry::class)),
        );

        $config = json_encode(['sw-color-brand-primary' => ['value' => '#ff0000']], \JSON_THROW_ON_ERROR);
        $output = $tool($salesChannelId, 'update', $config, false);

        static::assertNotNull($output->error);
        static::assertSame(McpToolError::INTERNAL_ERROR, $output->error->code);
        static::assertStringStartsWith('Theme update failed: ', $output->error->message);
        static::assertStringNotContainsString('SQLSTATE', $output->error->message);
        static::assertStringNotContainsString('db.internal', $output->error->message);
    }

    public function testMalformedConfigJsonReturnsError(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext(['theme:read', 'theme:update']));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            $this->createConnection($themeId, [$salesChannelId]),
            $this->errorMapper(),
        );

        $output = $tool($salesChannelId, 'update', 'not-json', false);

        static::assertTrue($output->isError());
        static::assertStringContainsString('Invalid JSON', $output->error->message);
        static::assertStringContainsString('config', $output->error->message);
    }

    public function testEmptySalesChannelIdReturnsError(): void
    {
        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            static::createStub(McpContextProvider::class),
            static::createStub(Connection::class),
            $this->errorMapper(),
        );

        $output = $tool('');

        static::assertTrue($output->isError());
        static::assertStringContainsString('salesChannelId is required', $output->error->message);
    }

    public function testMissingAclReturnsError(): void
    {
        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->createAdminContext([]));

        $tool = new ThemeConfigTool(
            static::createStub(ThemeService::class),
            $contextProvider,
            static::createStub(Connection::class),
            $this->errorMapper(),
        );

        $output = $tool(Uuid::randomHex(), 'get');

        static::assertTrue($output->isError());
    }

    /**
     * The tool issues three queries: the sales channel lookup, the name hint list and the theme
     * lookup. The two column queries are told apart by their parameters rather than their SQL, so
     * the stub survives any rewording of the statements.
     *
     * @param list<string> $resolvedIds sales channel IDs the lookup resolves to
     * @param list<string> $availableNames names offered as a hint when nothing resolves
     * @param array<string, mixed> $lookupParams receives the parameters bound by the lookup
     */
    private function createConnection(
        string|false $themeId,
        array $resolvedIds = [],
        array $availableNames = [],
        array &$lookupParams = [],
    ): Connection {
        $connection = static::createStub(Connection::class);

        // resolveThemeId() is the only remaining fetchOne() caller.
        $connection->method('fetchOne')->willReturn($themeId);

        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $sql, array $params = []) use ($resolvedIds, $availableNames, &$lookupParams): array {
                if ($params === []) {
                    return $availableNames;
                }

                $lookupParams = $params;

                return $resolvedIds;
            }
        );

        return $connection;
    }

    private function errorMapper(): McpToolErrorMapper
    {
        return new McpToolErrorMapper(new NullLogger(), static::createStub(DefinitionInstanceRegistry::class));
    }

    /**
     * @param list<string> $privileges
     */
    private function createAdminContext(array $privileges): Context
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions($privileges);

        return new Context($source);
    }
}
