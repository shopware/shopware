<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\Tool;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Privilege\McpToolPrivilegeEnforcer;
use Shopware\Core\Framework\Mcp\Privilege\McpToolPrivilegeReferenceHandler;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\EntityAggregateTool;
use Shopware\Core\Framework\Mcp\Tool\EntityDeleteTool;
use Shopware\Core\Framework\Mcp\Tool\EntityReadTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySchemaTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySearchTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySyncTool;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
use Shopware\Core\Framework\Mcp\Tool\MediaUploadTool;
use Shopware\Core\Framework\Mcp\Tool\OrderStateTool;
use Shopware\Core\Framework\Mcp\Tool\StateTransitionTool;
use Shopware\Core\Framework\Mcp\Tool\SystemConfigReadTool;
use Shopware\Core\Framework\Mcp\Tool\SystemConfigWriteTool;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Mcp\Tool\ThemeConfigTool;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The privileges a tool declares with #[McpToolRequires] are the privileges it needs, and the tool executor
 * enforces exactly those.
 *
 * Every case drives the real tool through the real executor chain (the privilege handler around the SDK's
 * reference handler) with a non-admin context, once per privilege the call needs:
 *
 * - With every privilege but one, the call must fail with `missing_privilege` for that one privilege.
 *   This fails when the declaration does not name a privilege the tool needs, or the executor does not enforce it.
 * - With exactly the declared privileges, the call must not fail with `missing_privilege`.
 *   This fails when the tool still checks a privilege on its own that it does not declare.
 *
 * Every tool that declares privileges needs a case, so a new tool cannot skip the test.
 *
 * @internal
 */
#[Package('framework')]
class McpToolDeclaredPrivilegesTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const MISSING_ID = '0192d6a0e8b97a8aa5c1e4b7a3c11111';

    private const EXISTING_TAX_ID = '0192d6a0e8b97a8aa5c1e4b7a3c22222';

    protected function setUp(): void
    {
        // The enforcer decides between create and update by whether the id exists, the transaction rolls this row back.
        static::getContainer()->get(Connection::class)->insert('tax', [
            'id' => Uuid::fromHexToBytes(self::EXISTING_TAX_ID),
            'tax_rate' => 5,
            'name' => 'MCP existing tax',
            'position' => 1,
            'created_at' => '2026-01-01 00:00:00.000',
        ]);

        // An existing mapping row, which the DAL writes again as an insert that needs only `create`.
        static::getContainer()->get(Connection::class)->executeStatement(
            'INSERT IGNORE INTO sales_channel_currency (sales_channel_id, currency_id) VALUES (:salesChannelId, :currencyId)',
            ['salesChannelId' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL), 'currencyId' => Uuid::fromHexToBytes(Defaults::CURRENCY)],
        );
    }

    /**
     * @param class-string $toolClass
     * @param array<string, mixed> $arguments
     * @param non-empty-list<string> $privileges
     * @param array<string, non-empty-list<string>> $reported
     */
    #[DataProvider('callProvider')]
    public function testACallNeedsExactlyTheDeclaredPrivileges(string $toolName, string $toolClass, array $arguments, array $privileges, array $reported = []): void
    {
        if ($toolName === 'shopware-order-state') {
            // The deprecated tool is removed with the major flag.
            Feature::skipTestIfActive('v6.8.0.0', $this);
        }

        $this->useContext($this->contextWith($privileges));

        static::assertSame($privileges, $this->enforcer()->requiredPrivileges($toolName, $arguments), 'The declaration of the tool differs from what the call needs.');

        $result = $this->call($toolName, $toolClass, $arguments);

        static::assertNotSame(McpToolError::MISSING_PRIVILEGE, $result->error?->code, \sprintf(
            'The tool needs a privilege it does not declare: %s',
            $result->error->message ?? '',
        ));
    }

    /**
     * @param class-string $toolClass
     * @param array<string, mixed> $arguments
     * @param non-empty-list<string> $privileges
     * @param array<string, non-empty-list<string>> $reported the privileges the error names when one is left out, if not only that one
     */
    #[DataProvider('callProvider')]
    public function testACallWithoutADeclaredPrivilegeNeverReachesTheTool(string $toolName, string $toolClass, array $arguments, array $privileges, array $reported = []): void
    {
        if ($toolName === 'shopware-order-state') {
            // The deprecated tool is removed with the major flag.
            Feature::skipTestIfActive('v6.8.0.0', $this);
        }

        $before = $this->writableState();

        foreach ($privileges as $missing) {
            $this->useContext($this->contextWith(array_values(array_diff($privileges, [$missing]))));

            $result = $this->call($toolName, $toolClass, $arguments);
            $expected = $reported[$missing] ?? [$missing];

            static::assertSame(McpToolError::MISSING_PRIVILEGE, $result->error?->code, \sprintf('The call ran without %s.', $missing));
            static::assertSame(['privileges' => $expected], $result->error->details);
            static::assertSame('Missing privilege: ' . implode(', ', $expected), $result->error->message);
            static::assertSame($before, $this->writableState(), \sprintf('A call denied for %s changed data.', $missing));
        }
    }

    public function testThePlainEntitySchemaNeedsNoPrivilege(): void
    {
        static::assertSame([], $this->enforcer()->requiredPrivileges('shopware-entity-schema', ['entity' => 'tax']));
        static::assertSame([], $this->enforcer()->requiredPrivileges('shopware-entity-schema', ['entity' => 'tax', 'includeStoredValues' => false]));
    }

    public function testEveryToolThatDeclaresPrivilegesHasACase(): void
    {
        $declared = array_keys(static::getContainer()->getParameter('shopware.mcp.tool_privilege_rules'));
        $covered = array_unique(array_column(iterator_to_array(self::callProvider(), false), 0));
        if (Feature::isActive('v6.8.0.0')) {
            // The deprecated tool is removed with the major flag.
            $covered = array_diff($covered, ['shopware-order-state']);
        }

        sort($declared);
        sort($covered);

        static::assertSame($declared, $covered, 'Add a case to callProvider() for every tool that declares #[McpToolRequires].');
    }

    /**
     * A caller without `create` and `update` gets both named for a record with an id, so it cannot tell whether the id exists.
     *
     * @return iterable<string, array{0: string, 1: class-string, 2: array<string, mixed>, 3: non-empty-list<string>, 4?: array<string, non-empty-list<string>>}>
     */
    public static function callProvider(): iterable
    {
        yield 'entity search' => ['shopware-entity-search', EntitySearchTool::class, ['entity' => 'tax'], ['tax:read']];
        yield 'entity read' => ['shopware-entity-read', EntityReadTool::class, ['entity' => 'tax', 'id' => self::MISSING_ID], ['tax:read']];
        yield 'entity aggregate' => ['shopware-entity-aggregate', EntityAggregateTool::class, ['entity' => 'tax', 'aggregations' => '[{"name":"c","type":"count","field":"id"}]'], ['tax:read']];
        yield 'entity delete' => ['shopware-entity-delete', EntityDeleteTool::class, ['entity' => 'tax', 'ids' => self::MISSING_ID], ['tax:delete']];
        yield 'entity schema with stored values' => ['shopware-entity-schema', EntitySchemaTool::class, ['entity' => 'tax', 'includeStoredValues' => true], ['tax:read']];
        yield 'entity upsert creates' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'tax', 'payload' => '{"name":"MCP","taxRate":5}'], ['tax:create']];
        yield 'entity upsert creates with a client generated id' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'tax', 'payload' => '{"id":"' . self::MISSING_ID . '","name":"MCP","taxRate":5}'], ['tax:create'], ['tax:create' => ['tax:create', 'tax:update']]];
        yield 'entity upsert updates' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'tax', 'payload' => '{"id":"' . self::EXISTING_TAX_ID . '","name":"MCP"}'], ['tax:update'], ['tax:update' => ['tax:create', 'tax:update']]];
        yield 'entity upsert creates and updates' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'tax', 'payload' => '[{"name":"MCP","taxRate":5},{"id":"' . self::EXISTING_TAX_ID . '","name":"MCP"}]'], ['tax:create', 'tax:update']];
        yield 'entity upsert in create mode with an existing id' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'tax', 'mode' => 'create', 'payload' => '{"id":"' . self::EXISTING_TAX_ID . '","name":"MCP"}'], ['tax:create']];
        yield 'entity upsert in update mode with a new record' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'tax', 'mode' => 'update', 'payload' => '[{"name":"MCP","taxRate":5},{"id":"' . self::EXISTING_TAX_ID . '","name":"MCP"}]'], ['tax:update']];
        yield 'entity upsert commits an update' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'tax', 'payload' => '{"id":"' . self::EXISTING_TAX_ID . '","name":"MCP"}', 'dryRun' => false], ['tax:update'], ['tax:update' => ['tax:create', 'tax:update']]];
        yield 'entity upsert commits a translation by its composite key' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'currency_translation', 'payload' => '{"currencyId":"' . Defaults::CURRENCY . '","languageId":"' . Defaults::LANGUAGE_SYSTEM . '","shortName":"MCP"}', 'dryRun' => false], ['currency:update']];
        yield 'entity upsert commits an existing mapping row' => ['shopware-entity-upsert', EntityUpsertTool::class, ['entity' => 'sales_channel_currency', 'payload' => '{"salesChannelId":"' . TestDefaults::SALES_CHANNEL . '","currencyId":"' . Defaults::CURRENCY . '"}', 'dryRun' => false], ['sales_channel_currency:create']];
        yield 'system config read' => ['shopware-system-config-read', SystemConfigReadTool::class, ['key' => 'core.listing.defaultSorting'], ['system_config:read']];
        yield 'system config write' => ['shopware-system-config-write', SystemConfigWriteTool::class, ['key' => 'core.mcp.privileges', 'value' => '"x"'], ['system_config:update']];
        yield 'order state preview' => ['shopware-order-state', OrderStateTool::class, ['orderNumber' => 'does-not-exist', 'orderAction' => 'cancel', 'deliveryAction' => 'ship'], ['order:read']];
        yield 'order state preview with an explicit dryRun' => ['shopware-order-state', OrderStateTool::class, ['orderNumber' => 'does-not-exist', 'orderAction' => 'cancel', 'deliveryAction' => 'ship', 'dryRun' => true], ['order:read']];
        yield 'order state commit' => ['shopware-order-state', OrderStateTool::class, ['orderNumber' => 'does-not-exist', 'orderAction' => 'cancel', 'transactionAction' => 'paid', 'deliveryAction' => 'ship', 'dryRun' => false], ['order:read', 'order:update', 'order_transaction:update', 'order_delivery:update']];
        yield 'entity sync creates' => ['shopware-entity-sync', EntitySyncTool::class, ['operations' => '[{"entity":"tax","action":"upsert","payload":[{"name":"MCP","taxRate":5}]}]'], ['tax:create']];
        yield 'entity sync creates with a client generated id' => ['shopware-entity-sync', EntitySyncTool::class, ['operations' => '[{"entity":"tax","action":"upsert","payload":[{"id":"' . self::MISSING_ID . '","name":"MCP","taxRate":5}]}]'], ['tax:create'], ['tax:create' => ['tax:create', 'tax:update']]];
        yield 'entity sync updates' => ['shopware-entity-sync', EntitySyncTool::class, ['operations' => '[{"entity":"tax","action":"upsert","payload":[{"id":"' . self::EXISTING_TAX_ID . '","name":"MCP"}]}]'], ['tax:update'], ['tax:update' => ['tax:create', 'tax:update']]];
        yield 'entity sync updates a record its id resolver names' => ['shopware-entity-sync', EntitySyncTool::class, ['operations' => '[{"entity":"currency","action":"upsert","payload":[{"id":{"resolver":"currency.iso_code","value":"EUR"},"factor":1}]}]', 'dryRun' => false], ['currency:update'], ['currency:update' => ['currency:create', 'currency:update']]];
        yield 'entity sync deletes' => ['shopware-entity-sync', EntitySyncTool::class, ['operations' => '[{"entity":"tax","action":"delete","payload":[{"id":"' . self::MISSING_ID . '"}]}]'], ['tax:delete']];
        yield 'entity sync commits a translation and a new record' => ['shopware-entity-sync', EntitySyncTool::class, ['operations' => '[{"entity":"currency_translation","action":"upsert","payload":[{"currencyId":"' . Defaults::CURRENCY . '","languageId":"' . Defaults::LANGUAGE_SYSTEM . '","shortName":"MCP"}]},{"entity":"tax","action":"upsert","payload":[{"name":"MCP","taxRate":5}]}]', 'dryRun' => false], ['currency:update', 'tax:create']];
        yield 'entity sync creates, updates and deletes on several entities' => ['shopware-entity-sync', EntitySyncTool::class, ['operations' => '[{"entity":"tax","action":"upsert","payload":[{"name":"MCP","taxRate":5}]},{"entity":"currency","action":"upsert","payload":[{"id":"' . Defaults::CURRENCY . '","name":"MCP"}]},{"entity":"tax","action":"delete","payload":[{"id":"' . self::MISSING_ID . '"}]}]'], ['tax:create', 'currency:update', 'tax:delete'], ['currency:update' => ['currency:create', 'currency:update']]];
        yield 'state transition preview' => ['shopware-state-transition', StateTransitionTool::class, ['transitions' => self::stateTransitions('order', 'order_delivery')], ['order:read', 'order_delivery:read']];
        yield 'state transition commit' => ['shopware-state-transition', StateTransitionTool::class, ['transitions' => self::stateTransitions('order', 'order_transaction', 'order'), 'dryRun' => false], ['order:read', 'order_transaction:read', 'order:update', 'order_transaction:update']];
        yield 'media upload' => ['shopware-media-upload', MediaUploadTool::class, ['url' => 'not-a-url'], ['media:create']];
        yield 'media upload to a product' => ['shopware-media-upload', MediaUploadTool::class, ['url' => 'not-a-url', 'productId' => self::MISSING_ID], ['media:create', 'product:update']];
        yield 'theme config read' => ['shopware-theme-config', ThemeConfigTool::class, ['salesChannelId' => 'No such sales channel'], ['theme:read']];
        yield 'theme config update' => ['shopware-theme-config', ThemeConfigTool::class, ['salesChannelId' => 'No such sales channel', 'action' => 'update'], ['theme:read', 'theme:update']];
    }

    #[After]
    protected function emptyTheRequestStack(): void
    {
        $requestStack = static::getContainer()->get('request_stack');
        \assert($requestStack instanceof RequestStack);

        // The request of useContext() would otherwise stay on the stack of the shared kernel, and every later
        // test that sends an in-process request (the OAuth token request of authorizeBrowser()) then fails.
        while ($requestStack->pop() !== null) {
        }
    }

    private static function stateTransitions(string ...$entities): string
    {
        return json_encode(array_map(
            static fn (string $entity): array => ['entity' => $entity, 'id' => self::MISSING_ID, 'action' => 'cancel'],
            $entities,
        ), \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param class-string $toolClass
     */
    private function call(string $toolName, string $toolClass, array $arguments): McpToolResult
    {
        $container = static::getContainer();

        $contextProvider = $container->get(McpContextProvider::class);
        \assert($contextProvider instanceof McpContextProvider);

        $handler = new McpToolPrivilegeReferenceHandler(
            new ReferenceHandler($container),
            $this->enforcer(),
            $contextProvider,
        );

        $reference = new ToolReference(new Tool($toolName, null, ['type' => 'object', 'properties' => []], null, null), $toolClass);

        try {
            $result = $handler->handle($reference, $arguments + ['_session' => new Session(new InMemorySessionStore())]);
        } catch (\Throwable $exception) {
            // What McpToolResultReferenceHandler does in front of this handler on a server
            $mapper = $container->get(McpToolErrorMapper::class);
            \assert($mapper instanceof McpToolErrorMapper);
            $result = new McpToolResult(error: $mapper->map($exception));
        }

        static::assertInstanceOf(McpToolResult::class, $result);

        return $result;
    }

    private function enforcer(): McpToolPrivilegeEnforcer
    {
        $enforcer = static::getContainer()->get(McpToolPrivilegeEnforcer::class);
        \assert($enforcer instanceof McpToolPrivilegeEnforcer);

        return $enforcer;
    }

    /**
     * The rows a denied call in callProvider() could write: the existing tax and the currency translation.
     *
     * @return array<string, mixed>
     */
    private function writableState(): array
    {
        $connection = static::getContainer()->get(Connection::class);

        return [
            'taxes' => $connection->fetchAllAssociative('SELECT LOWER(HEX(id)) AS id, name, tax_rate FROM tax ORDER BY id'),
            'currencyTranslations' => $connection->fetchAllAssociative('SELECT LOWER(HEX(currency_id)) AS currency_id, LOWER(HEX(language_id)) AS language_id, short_name, name FROM currency_translation ORDER BY currency_id, language_id'),
        ];
    }

    /**
     * @param list<string> $privileges
     */
    private function contextWith(array $privileges): Context
    {
        $source = new AdminApiSource(Uuid::randomHex(), null);
        $source->setPermissions($privileges);

        return new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);
    }

    /**
     * The tools read the context of the request, as they do behind the HTTP endpoint.
     */
    private function useContext(Context $context): void
    {
        $requestStack = static::getContainer()->get('request_stack');
        \assert($requestStack instanceof RequestStack);

        while ($requestStack->pop() !== null) {
        }

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $context);
        $requestStack->push($request);
    }
}
