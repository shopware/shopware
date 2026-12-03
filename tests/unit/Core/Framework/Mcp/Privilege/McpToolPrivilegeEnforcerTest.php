<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Privilege;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\Privilege\McpToolPrivilegeEnforcer;

/**
 * @internal
 *
 * @phpstan-import-type PrivilegeRule from McpToolPrivilegeEnforcer
 */
#[Package('framework')]
#[CoversClass(McpToolPrivilegeEnforcer::class)]
class McpToolPrivilegeEnforcerTest extends TestCase
{
    public function testStaticPrivilegeIsAlwaysRequired(): void
    {
        $enforcer = $this->enforcer(['tool' => [$this->rule(privilege: 'system_config:read')]]);

        static::assertSame(['system_config:read'], $enforcer->requiredPrivileges('tool', []));
    }

    public function testEntityPrivilegeIsNamedAfterTheEntityArgument(): void
    {
        $enforcer = $this->enforcer(['tool' => [$this->rule(entityParam: 'entity', operations: ['read'])]]);

        static::assertSame(['product:read'], $enforcer->requiredPrivileges('tool', ['entity' => 'product']));
    }

    public function testEntityPrivilegeNeedsAnEntity(): void
    {
        $enforcer = $this->enforcer(['tool' => [$this->rule(entityParam: 'entity', operations: ['read'])]]);

        static::assertSame([], $enforcer->requiredPrivileges('tool', []));
        static::assertSame([], $enforcer->requiredPrivileges('tool', ['entity' => '']));
        static::assertSame([], $enforcer->requiredPrivileges('tool', ['entity' => ['product']]));
    }

    public function testAToolWithoutRulesRequiresNothing(): void
    {
        static::assertSame([], $this->enforcer([])->requiredPrivileges('unknown', ['entity' => 'product']));
    }

    public function testPrivilegesOfSeveralRulesAreMergedWithoutDuplicates(): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(privilege: 'order:read'),
            $this->rule(entityParam: 'entity', operations: ['read']),
        ]]);

        static::assertSame(['order:read'], $enforcer->requiredPrivileges('tool', ['entity' => 'order']));
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('whenArgumentProvider')]
    public function testWhenArgument(array $arguments, array $expected): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(privilege: 'media:create'),
            $this->rule(privilege: 'product:update', whenArgument: 'productId'),
        ]]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function whenArgumentProvider(): iterable
    {
        yield 'missing' => [[], ['media:create']];
        yield 'null' => [['productId' => null], ['media:create']];
        yield 'empty string' => [['productId' => ''], ['media:create']];
        yield 'empty array' => [['productId' => []], ['media:create']];
        yield 'set' => [['productId' => 'abc'], ['media:create', 'product:update']];
        yield 'zero is set' => [['productId' => '0'], ['media:create', 'product:update']];
        yield 'false is set' => [['productId' => false], ['media:create', 'product:update']];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('whenArgumentEqualsProvider')]
    public function testWhenArgumentEquals(array $arguments, array $expected): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(privilege: 'theme:read'),
            $this->rule(privilege: 'theme:update', whenArgument: 'action', whenArgumentEquals: 'update'),
        ]]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function whenArgumentEqualsProvider(): iterable
    {
        yield 'missing, the tool defaults to get' => [[], ['theme:read']];
        yield 'null' => [['action' => null], ['theme:read']];
        yield 'other value' => [['action' => 'get'], ['theme:read']];
        yield 'another case is another value' => [['action' => 'Update'], ['theme:read']];
        yield 'equal' => [['action' => 'update'], ['theme:read', 'theme:update']];
        yield 'not a scalar is not told apart' => [['action' => ['update']], ['theme:read', 'theme:update']];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('exceptDryRunProvider')]
    public function testExceptDryRun(array $arguments, array $expected): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(privilege: 'order:read'),
            $this->rule(privilege: 'order:update', whenArgument: 'orderAction', exceptDryRun: true),
            $this->rule(privilege: 'order_delivery:update', whenArgument: 'deliveryAction', exceptDryRun: true),
        ]]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function exceptDryRunProvider(): iterable
    {
        yield 'dry run by default' => [['orderAction' => 'cancel'], ['order:read']];
        yield 'dry run explicitly' => [['orderAction' => 'cancel', 'dryRun' => true], ['order:read']];
        yield 'commit' => [['orderAction' => 'cancel', 'dryRun' => false], ['order:read', 'order:update']];
        yield 'commit of two actions' => [
            ['orderAction' => 'cancel', 'deliveryAction' => 'ship', 'dryRun' => false],
            ['order:read', 'order:update', 'order_delivery:update'],
        ];
        yield 'commit without an action needs no write' => [['dryRun' => false], ['order:read']];
        yield 'only a literal true is a dry run, a string is not' => [['orderAction' => 'cancel', 'dryRun' => 'false'], ['order:read', 'order:update']];
        yield 'null is not a dry run' => [['orderAction' => 'cancel', 'dryRun' => null], ['order:read', 'order:update']];
        yield 'zero is not a dry run' => [['orderAction' => 'cancel', 'dryRun' => 0], ['order:read', 'order:update']];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('recordsProvider')]
    public function testRecordsArgumentPicksCreateAndUpdatePerRecord(array $arguments, array $expected): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload'),
        ]]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments + ['entity' => 'product']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function recordsProvider(): iterable
    {
        yield 'one record without id' => [['payload' => '{"name":"a"}'], ['product:create']];
        yield 'one record with id' => [['payload' => '{"id":"1","name":"a"}'], ['product:update']];
        yield 'list of new records' => [['payload' => '[{"name":"a"},{"name":"b"}]'], ['product:create']];
        yield 'list of existing records' => [['payload' => '[{"id":"1"},{"id":"2"}]'], ['product:update']];
        yield 'a mixed list needs both' => [['payload' => '[{"name":"a"},{"id":"2"}]'], ['product:create', 'product:update']];
        yield 'an empty list needs create, like the tool did' => [['payload' => '[]'], ['product:create']];
        yield 'a record that is no object counts as new' => [['payload' => '["a"]'], ['product:create']];
        yield 'invalid json needs both' => [['payload' => '{nope'], ['product:create', 'product:update']];
        yield 'a json scalar needs both' => [['payload' => '12'], ['product:create', 'product:update']];
        yield 'missing records need both' => [[], ['product:create', 'product:update']];
        yield 'a null id is no id' => [['payload' => '{"id":null,"name":"a"}'], ['product:create']];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('operationsProvider')]
    public function testOperationsArgumentPicksThePrivilegesOfEveryOperation(array $arguments, array $expected): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(entityParam: 'entity', operations: ['create', 'update', 'delete'], operationsArgument: 'operations'),
        ]]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function operationsProvider(): iterable
    {
        yield 'a delete needs delete' => [['operations' => '[{"entity":"product","action":"delete","payload":[{"id":"1"}]}]'], ['product:delete']];
        yield 'a delete by criteria needs delete' => [['operations' => '[{"entity":"product","action":"delete","criteria":[]}]'], ['product:delete']];
        yield 'an upsert picks create and update per record' => [['operations' => '[{"entity":"product","action":"upsert","payload":[{"name":"a"},{"id":"1"}]}]'], ['product:create', 'product:update']];
        yield 'every entity of the batch counts' => [['operations' => '[{"entity":"product","action":"upsert","payload":[{"id":"1"}]},{"entity":"category","action":"delete","payload":[{"id":"2"}]}]'], ['product:update', 'category:delete']];
        yield 'operations keyed by name' => [['operations' => '{"a":{"entity":"tax","action":"upsert","payload":[{"name":"a"}]}}'], ['tax:create']];
        yield 'an upsert without records needs nothing' => [['operations' => '[{"entity":"product","action":"upsert","payload":[]}]'], []];
        yield 'an operation without entity names nothing' => [['operations' => '[{"action":"delete","payload":[{"id":"1"}]},"x"]'], []];
        yield 'invalid json names nothing' => [['operations' => '{nope'], []];
        yield 'missing operations name nothing' => [[], []];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('entitiesInRecordsProvider')]
    public function testEntityKeyNamesTheEntityOfEveryRecord(array $arguments, array $expected): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(operations: ['read'], recordsArgument: 'transitions', entityKey: 'entity'),
            $this->rule(operations: ['update'], recordsArgument: 'transitions', entityKey: 'entity', exceptDryRun: true),
        ]]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function entitiesInRecordsProvider(): iterable
    {
        $order = '{"entity":"order","id":"1","action":"cancel"}';
        $transaction = '{"entity":"order_transaction","id":"2","action":"paid"}';

        yield 'a dry run needs read only' => [['transitions' => '[' . $order . ',' . $transaction . ']'], ['order:read', 'order_transaction:read']];
        yield 'a commit needs read and update per entity' => [['transitions' => '[' . $order . ',' . $transaction . ']', 'dryRun' => false], ['order:read', 'order_transaction:read', 'order:update', 'order_transaction:update']];
        yield 'an entity named twice counts once' => [['transitions' => '[' . $order . ',' . $order . ']', 'dryRun' => false], ['order:read', 'order:update']];
        yield 'one object instead of a list' => [['transitions' => $order, 'dryRun' => false], ['order:read', 'order:update']];
        yield 'an array that was not sent as a string' => [['transitions' => [['entity' => 'order']], 'dryRun' => false], ['order:read', 'order:update']];
        yield 'a record without an entity names nothing' => [['transitions' => '[{"id":"1"},' . $order . ']'], ['order:read']];
        yield 'an entity that is no string names nothing' => [['transitions' => '[{"entity":5},{"entity":["order"]},{"entity":""}]', 'dryRun' => false], []];
        yield 'invalid json names nothing' => [['transitions' => '{nope', 'dryRun' => false], []];
        yield 'missing records name nothing' => [['dryRun' => false], []];
    }

    public function testMissingPrivilegesAreTheRequiredOnesTheContextLacks(): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(privilege: 'order:read'),
            $this->rule(privilege: 'order:update'),
            $this->rule(privilege: 'order_delivery:update'),
        ]]);

        $missing = $enforcer->missingPrivileges($this->context(['order:read']), 'tool', []);

        static::assertSame(['order:update', 'order_delivery:update'], $missing);
    }

    public function testNothingIsMissingWithEveryPrivilege(): void
    {
        $enforcer = $this->enforcer(['tool' => [$this->rule(privilege: 'order:read')]]);

        static::assertSame([], $enforcer->missingPrivileges($this->context(['order:read']), 'tool', []));
    }

    public function testAContextWithoutAdminSourceIsNotRestricted(): void
    {
        $enforcer = $this->enforcer(['tool' => [$this->rule(privilege: 'order:read')]]);

        static::assertSame([], $enforcer->missingPrivileges(Context::createDefaultContext(), 'tool', []));
    }

    public function testAnAppToolDeclaresItsPrivilegesInTheApp(): void
    {
        $provider = $this->createMock(AppMcpPrivilegeProvider::class);
        $provider->expects($this->once())->method('getAppToolPrivileges')->willReturn([
            'my-app-sync-orders' => ['order:read', 'order:read', 'product:update'],
        ]);

        $enforcer = new McpToolPrivilegeEnforcer([], $provider);

        $missing = $enforcer->missingPrivileges($this->context(['order:read']), 'my-app-sync-orders', [], true);

        static::assertSame(['product:update'], $missing);
    }

    public function testAnAppToolWithoutDeclarationRequiresNothing(): void
    {
        $provider = static::createStub(AppMcpPrivilegeProvider::class);
        $provider->method('getAppToolPrivileges')->willReturn([]);

        $enforcer = new McpToolPrivilegeEnforcer([], $provider);

        static::assertSame([], $enforcer->requiredPrivileges('my-app-sync-orders', [], true));
    }

    public function testACoreToolDoesNotReadTheAppStorage(): void
    {
        $provider = $this->createMock(AppMcpPrivilegeProvider::class);
        $provider->expects($this->never())->method('getAppToolPrivileges');

        $enforcer = new McpToolPrivilegeEnforcer(['tool' => [$this->rule(privilege: 'order:read')]], $provider);

        static::assertSame(['order:read'], $enforcer->requiredPrivileges('tool', []));
    }

    /**
     * @param array<string, list<PrivilegeRule>> $rules
     */
    private function enforcer(array $rules): McpToolPrivilegeEnforcer
    {
        return new McpToolPrivilegeEnforcer($rules, static::createStub(AppMcpPrivilegeProvider::class));
    }

    /**
     * @param list<string> $operations
     *
     * @return PrivilegeRule
     */
    private function rule(
        ?string $privilege = null,
        ?string $entityParam = null,
        array $operations = [],
        ?string $whenArgument = null,
        ?string $whenArgumentEquals = null,
        bool $exceptDryRun = false,
        ?string $recordsArgument = null,
        ?string $operationsArgument = null,
        ?string $entityKey = null,
    ): array {
        return [
            'privilege' => $privilege,
            'entityParam' => $entityParam,
            'operations' => $operations,
            'whenArgument' => $whenArgument,
            'whenArgumentEquals' => $whenArgumentEquals,
            'exceptDryRun' => $exceptDryRun,
            'recordsArgument' => $recordsArgument,
            'operationsArgument' => $operationsArgument,
            'entityKey' => $entityKey,
        ];
    }

    /**
     * @param list<string> $permissions
     */
    private function context(array $permissions): Context
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions($permissions);

        return new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);
    }
}
