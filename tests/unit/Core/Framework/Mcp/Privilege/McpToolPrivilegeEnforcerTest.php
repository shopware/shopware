<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Privilege;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\Privilege\McpToolPrivilegeEnforcer;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 *
 * @phpstan-import-type PrivilegeRule from McpToolPrivilegeEnforcer
 */
#[Package('framework')]
#[CoversClass(McpToolPrivilegeEnforcer::class)]
class McpToolPrivilegeEnforcerTest extends TestCase
{
    private const EXISTING_A = '0190a5f0e5a07b6a8f3e1d2c3b4a5968';
    private const EXISTING_B = '0190a5f0e5a07b6a8f3e1d2c3b4a5969';
    private const NEW_A = '0190a5f0e5a07b6a8f3e1d2c3b4a5970';
    private const NEW_B = '0190a5f0e5a07b6a8f3e1d2c3b4a5971';
    private const DRAFT_VERSION = '0190a5f0e5a07b6a8f3e1d2c3b4a5980';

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
        yield 'false' => [['productId' => false], ['media:create']];
        yield 'true is set' => [['productId' => true], ['media:create', 'product:update']];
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
        ]], [self::EXISTING_A, self::EXISTING_B]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments + ['entity' => 'product']));
    }

    public function testACreateOnlyPrincipalMayWriteANewRecordWithAClientId(): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload'),
        ]], [self::EXISTING_A]);
        $arguments = ['entity' => 'product', 'payload' => '[{"id":"' . self::NEW_A . '"}]'];

        static::assertSame([], $enforcer->missingPrivileges($this->context(['product:create']), 'tool', $arguments));
    }

    public function testAnUpdateOnlyPrincipalIsDeniedANewClientId(): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload'),
        ]], [self::EXISTING_A]);

        $missing = $enforcer->missingPrivileges($this->context(['product:update']), 'tool', ['entity' => 'product', 'payload' => '{"id":"' . self::NEW_A . '"}']);
        static::assertSame(['product:create'], $missing);

        $missing = $enforcer->missingPrivileges($this->context(['product:update']), 'tool', ['entity' => 'product', 'payload' => '{"id":"' . self::EXISTING_A . '"}']);
        static::assertSame([], $missing);
    }

    public function testACreateOnlyPrincipalIsDeniedAnExistingId(): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload'),
        ]], [self::EXISTING_A]);

        $missing = $enforcer->missingPrivileges($this->context(['product:create']), 'tool', ['entity' => 'product', 'payload' => '[{"id":"' . self::NEW_A . '"},{"id":"' . self::EXISTING_A . '"}]']);

        static::assertSame(['product:update'], $missing);
    }

    public function testTheIdLookupOfAVersionedEntityIsLimitedToTheLiveVersionWithoutAContext(): void
    {
        $enforcer = $this->versionedEnforcer(Defaults::LIVE_VERSION);

        static::assertSame(['product:create'], $enforcer->requiredPrivileges('tool', ['entity' => 'product', 'payload' => '{"id":"' . self::NEW_A . '"}']));
    }

    public function testTheIdLookupOfAVersionedEntityIsLimitedToTheVersionOfTheContext(): void
    {
        $versionId = Uuid::randomHex();
        $enforcer = $this->versionedEnforcer($versionId);
        $context = $this->context(['product:create'])->createWithVersionId($versionId);

        static::assertSame([], $enforcer->missingPrivileges($context, 'tool', ['entity' => 'product', 'payload' => '{"id":"' . self::NEW_A . '"}']));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('recordVersionProvider')]
    public function testTheIdLookupOfAVersionedEntityUsesTheVersionOfTheRecord(string $payload, array $expected): void
    {
        $enforcer = $this->enforcerWithVersions([
            Defaults::LIVE_VERSION => [self::EXISTING_A],
            self::DRAFT_VERSION => [self::EXISTING_B],
        ]);

        static::assertSame($expected, $enforcer->missingPrivileges($this->context(['product:update']), 'tool', ['entity' => 'product', 'payload' => $payload]));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function recordVersionProvider(): iterable
    {
        yield 'an id that exists only in the version of the record' => ['{"id":"' . self::EXISTING_B . '","versionId":"' . self::DRAFT_VERSION . '"}', []];
        yield 'an id that exists only in the version of the context' => ['{"id":"' . self::EXISTING_A . '","versionId":"' . self::DRAFT_VERSION . '"}', ['product:create']];
        yield 'records of several versions' => ['[{"id":"' . self::EXISTING_A . '"},{"id":"' . self::EXISTING_B . '","versionId":"' . self::DRAFT_VERSION . '"}]', []];
        yield 'an invalid version falls back to the version of the context' => ['{"id":"' . self::EXISTING_B . '","versionId":"draft"}', ['product:create']];
    }

    public function testNoQueryRunsForACallerWithCreateAndUpdate(): void
    {
        $enforcer = $this->enforcerWithoutIdLookup();

        static::assertSame([], $enforcer->missingPrivileges($this->context(['product:create', 'product:update']), 'tool', ['entity' => 'product', 'payload' => '{"id":"' . self::EXISTING_A . '"}']));
    }

    public function testARecordOfAnEntityWithoutAnIdPrimaryKeyCountsAsExisting(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');

        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'product_tag';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new IdField('product_id', 'productId'))->addFlags(new PrimaryKey(), new Required()),
                    (new IdField('tag_id', 'tagId'))->addFlags(new PrimaryKey(), new Required()),
                ]);
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($definition);

        $enforcer = new McpToolPrivilegeEnforcer(
            ['tool' => [$this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload')]],
            ['tool'],
            static::createStub(AppMcpPrivilegeProvider::class),
            $registry,
            $connection,
        );

        $missing = $enforcer->missingPrivileges($this->context(['product_tag:create']), 'tool', ['entity' => 'product_tag', 'payload' => '{"id":"' . self::NEW_A . '"}']);

        static::assertSame(['product_tag:update'], $missing);
    }

    /**
     * A caller without any write privilege on the entity must not learn which ids exist in its table.
     */
    public function testACallerWithoutCreateAndUpdateGetsTheSameAnswerForEveryId(): void
    {
        $enforcer = $this->enforcerWithoutIdLookup();

        foreach ([self::EXISTING_A, self::NEW_A] as $id) {
            $missing = $enforcer->missingPrivileges($this->context(['tag:update']), 'tool', ['entity' => 'product', 'payload' => '{"id":"' . $id . '"}']);

            static::assertSame(['product:create', 'product:update'], $missing);
        }

        $missing = $enforcer->missingPrivileges($this->context([]), 'tool', ['entity' => 'product', 'payload' => '{"name":"a"}']);
        static::assertSame(['product:create'], $missing);
    }

    public function testNoQueryRunsForRecordsWithoutAUsableId(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);

        $enforcer = new McpToolPrivilegeEnforcer(
            ['tool' => [$this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload')]],
            ['tool'],
            static::createStub(AppMcpPrivilegeProvider::class),
            $registry,
            $connection,
        );

        static::assertSame(['product:create'], $enforcer->requiredPrivileges('tool', ['entity' => 'product', 'payload' => '[{"name":"a"},{"id":"nope"}]']));
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('modeProvider')]
    public function testModeArgumentNeedsOnlyTheOperationOfTheMode(array $arguments, array $expected): void
    {
        $enforcer = $this->enforcer(['tool' => [
            $this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload', modeArgument: 'mode'),
        ]], [self::EXISTING_A]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments + ['entity' => 'product']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function modeProvider(): iterable
    {
        yield 'create with an existing id needs only create' => [['mode' => 'create', 'payload' => '{"id":"' . self::EXISTING_A . '"}'], ['product:create']];
        yield 'create with new and existing records needs only create' => [['mode' => 'create', 'payload' => '[{"name":"a"},{"id":"' . self::EXISTING_A . '"}]'], ['product:create']];
        yield 'update without an id needs only update' => [['mode' => 'update', 'payload' => '{"name":"a"}'], ['product:update']];
        yield 'update with new and existing records needs only update' => [['mode' => 'update', 'payload' => '[{"id":"' . self::NEW_A . '"},{"id":"' . self::EXISTING_A . '"}]'], ['product:update']];
        yield 'update with invalid json needs only update' => [['mode' => 'update', 'payload' => '{nope'], ['product:update']];
        yield 'upsert decides by the records' => [['mode' => 'upsert', 'payload' => '{"id":"' . self::EXISTING_A . '"}'], ['product:update']];
        yield 'upsert of a new record decides by the records' => [['mode' => 'upsert', 'payload' => '{"id":"' . self::NEW_A . '"}'], ['product:create']];
        yield 'no mode decides by the records' => [['payload' => '[{"name":"a"},{"id":"' . self::EXISTING_A . '"}]'], ['product:create', 'product:update']];
        yield 'an unknown mode needs both' => [['mode' => 'replace', 'payload' => '{"name":"a"}'], ['product:create', 'product:update']];
        yield 'a mode in another case needs both' => [['mode' => 'CREATE', 'payload' => '{"name":"a"}'], ['product:create', 'product:update']];
        yield 'a null mode needs both' => [['mode' => null, 'payload' => '{"name":"a"}'], ['product:create', 'product:update']];
        yield 'a mode that is no string needs both' => [['mode' => ['create'], 'payload' => '{"name":"a"}'], ['product:create', 'product:update']];
    }

    public function testAModeOfOneOperationLooksNoIdUp(): void
    {
        $enforcer = $this->enforcerWithoutIdLookup('mode');
        $existing = '{"id":"' . self::EXISTING_A . '"}';

        static::assertSame([], $enforcer->missingPrivileges($this->context(['product:create']), 'tool', ['entity' => 'product', 'mode' => 'create', 'payload' => $existing]));
        static::assertSame([], $enforcer->missingPrivileges($this->context(['product:update']), 'tool', ['entity' => 'product', 'mode' => 'update', 'payload' => '{"id":"' . self::NEW_A . '"}']));
        static::assertSame(['product:create'], $enforcer->missingPrivileges($this->context([]), 'tool', ['entity' => 'product', 'mode' => 'create', 'payload' => $existing]));
    }

    public function testAModeThatIsNoOperationOfTheRuleNeedsEveryOperation(): void
    {
        $enforcer = $this->enforcer(['update' => [
            $this->rule(entityParam: 'entity', operations: ['update'], modeArgument: 'mode'),
        ], 'write' => [
            $this->rule(entityParam: 'entity', operations: ['create', 'update'], modeArgument: 'mode'),
        ]]);

        static::assertSame(['product:update'], $enforcer->requiredPrivileges('update', ['entity' => 'product', 'mode' => 'create']));
        static::assertSame(['product:create'], $enforcer->requiredPrivileges('write', ['entity' => 'product', 'mode' => 'create']));
        static::assertSame(['product:create', 'product:update'], $enforcer->requiredPrivileges('write', ['entity' => 'product', 'mode' => 'upsert']));
    }

    /**
     * The tool rejects an unknown entity and suggests the one the caller meant, so no privilege of it may stop the call first.
     */
    public function testAnUnknownEntityNamesNoPrivilege(): void
    {
        $enforcer = $this->enforcer(['read' => [
            $this->rule(entityParam: 'entity', operations: ['read']),
        ], 'write' => [
            $this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload'),
        ]], [self::EXISTING_A]);

        static::assertSame([], $enforcer->missingPrivileges($this->context([]), 'read', ['entity' => 'manufacturer']));
        static::assertSame([], $enforcer->missingPrivileges($this->context([]), 'write', ['entity' => 'nope', 'payload' => '{"id":"' . self::EXISTING_A . '"}']));
    }

    public function testAClassBasedToolWithoutRulesDoesNotReadTheAppStorage(): void
    {
        $provider = $this->createMock(AppMcpPrivilegeProvider::class);
        $provider->expects($this->never())->method('getAppToolPrivileges');

        $enforcer = new McpToolPrivilegeEnforcer([], ['shopware-no-privilege'], $provider, static::createStub(DefinitionInstanceRegistry::class), static::createStub(Connection::class));

        static::assertSame([], $enforcer->requiredPrivileges('shopware-no-privilege', []));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function recordsProvider(): iterable
    {
        yield 'one record without id' => [['payload' => '{"name":"a"}'], ['product:create']];
        yield 'one record with an existing id' => [['payload' => '{"id":"' . self::EXISTING_A . '","name":"a"}'], ['product:update']];
        yield 'one record with a client generated id of a new record' => [['payload' => '{"id":"' . self::NEW_A . '","name":"a"}'], ['product:create']];
        yield 'an upper case id is no valid id and counts as new' => [['payload' => '{"id":"' . strtoupper(self::EXISTING_A) . '"}'], ['product:create']];
        yield 'an id that is no uuid counts as new' => [['payload' => '{"id":"1","name":"a"}'], ['product:create']];
        yield 'an id that is no string counts as new' => [['payload' => '{"id":12}'], ['product:create']];
        yield 'list of new records' => [['payload' => '[{"name":"a"},{"name":"b"}]'], ['product:create']];
        yield 'list of existing records' => [['payload' => '[{"id":"' . self::EXISTING_A . '"},{"id":"' . self::EXISTING_B . '"}]'], ['product:update']];
        yield 'list of new records with client ids' => [['payload' => '[{"id":"' . self::NEW_A . '"},{"id":"' . self::NEW_B . '"}]'], ['product:create']];
        yield 'a mixed list needs both' => [['payload' => '[{"name":"a"},{"id":"' . self::EXISTING_A . '"}]'], ['product:create', 'product:update']];
        yield 'a new and an existing id need both' => [['payload' => '[{"id":"' . self::NEW_A . '"},{"id":"' . self::EXISTING_A . '"}]'], ['product:create', 'product:update']];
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
        ]], [self::EXISTING_A]);

        static::assertSame($expected, $enforcer->requiredPrivileges('tool', $arguments));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function operationsProvider(): iterable
    {
        yield 'a delete needs delete' => [['operations' => '[{"entity":"product","action":"delete","payload":[{"id":"1"}]}]'], ['product:delete']];
        yield 'a delete by criteria needs delete' => [['operations' => '[{"entity":"product","action":"delete","criteria":[]}]'], ['product:delete']];
        yield 'an upsert picks create and update per record' => [['operations' => '[{"entity":"product","action":"upsert","payload":[{"name":"a"},{"id":"' . self::EXISTING_A . '"}]}]'], ['product:create', 'product:update']];
        yield 'a new client id needs create' => [['operations' => '[{"entity":"product","action":"upsert","payload":[{"id":"' . self::NEW_A . '"}]}]'], ['product:create']];
        yield 'an id that is no uuid needs create' => [['operations' => '[{"entity":"product","action":"upsert","payload":[{"id":"1"}]}]'], ['product:create']];
        yield 'an unknown entity names nothing' => [['operations' => '[{"entity":"nope","action":"upsert","payload":[{"id":"' . self::EXISTING_A . '"}]},{"entity":"nope","action":"delete","payload":[{"id":"2"}]},{"entity":"tax","action":"upsert","payload":[{"name":"a"}]}]'], ['tax:create']];
        yield 'every entity of the batch counts' => [['operations' => '[{"entity":"product","action":"upsert","payload":[{"id":"' . self::EXISTING_A . '"}]},{"entity":"category","action":"delete","payload":[{"id":"2"}]}]'], ['product:update', 'category:delete']];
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
        yield 'an unknown entity names nothing' => [['transitions' => '[{"entity":"transaction","id":"2","action":"paid"},' . $order . ']', 'dryRun' => false], ['order:read', 'order:update']];
        yield 'invalid json names nothing' => [['transitions' => '{nope', 'dryRun' => false], []];
        yield 'missing records name nothing' => [['dryRun' => false], []];
    }

    public function testABatchLooksUpTheIdsOfAnEntityOnce(): void
    {
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($this->definition(false));

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchFirstColumn')->willReturn([self::EXISTING_A]);

        $enforcer = new McpToolPrivilegeEnforcer(
            ['tool' => [$this->rule(entityParam: 'entity', operations: ['create', 'update', 'delete'], operationsArgument: 'operations')]],
            ['tool'],
            static::createStub(AppMcpPrivilegeProvider::class),
            $registry,
            $connection,
        );

        $batch = '[{"entity":"product","action":"upsert","payload":[{"id":"' . self::EXISTING_A . '"}]},{"entity":"product","action":"upsert","payload":[{"id":"' . self::NEW_A . '"}]}]';

        static::assertSame(['product:create', 'product:update'], $enforcer->requiredPrivileges('tool', ['operations' => $batch]));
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

        $enforcer = new McpToolPrivilegeEnforcer([], [], $provider, static::createStub(DefinitionInstanceRegistry::class), static::createStub(Connection::class));

        $missing = $enforcer->missingPrivileges($this->context(['order:read']), 'my-app-sync-orders', []);

        static::assertSame(['product:update'], $missing);
    }

    public function testAnAppToolWithoutDeclarationRequiresNothing(): void
    {
        $provider = static::createStub(AppMcpPrivilegeProvider::class);
        $provider->method('getAppToolPrivileges')->willReturn([]);

        $enforcer = new McpToolPrivilegeEnforcer([], [], $provider, static::createStub(DefinitionInstanceRegistry::class), static::createStub(Connection::class));

        static::assertSame([], $enforcer->requiredPrivileges('my-app-sync-orders', []));
    }

    public function testACoreToolDoesNotReadTheAppStorage(): void
    {
        $provider = $this->createMock(AppMcpPrivilegeProvider::class);
        $provider->expects($this->never())->method('getAppToolPrivileges');

        $enforcer = new McpToolPrivilegeEnforcer(['tool' => [$this->rule(privilege: 'order:read')]], ['tool'], $provider, static::createStub(DefinitionInstanceRegistry::class), static::createStub(Connection::class));

        static::assertSame(['order:read'], $enforcer->requiredPrivileges('tool', []));
    }

    /**
     * @param array<string, list<PrivilegeRule>> $rules
     * @param list<string> $existingIds
     */
    private function enforcer(array $rules, array $existingIds = []): McpToolPrivilegeEnforcer
    {
        $definition = $this->definition(false);

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturnCallback(static fn (string $entity): bool => \in_array($entity, ['product', 'order', 'order_transaction', 'category', 'tax'], true));
        $registry->method('getByEntityName')->willReturn($definition);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static fn (string $query, array $params): array => array_values(array_filter(
                array_map(static fn (string $bytes): string => Uuid::fromBytesToHex($bytes), $params['ids']),
                static fn (string $id): bool => \in_array($id, $existingIds, true),
            )),
        );

        return new McpToolPrivilegeEnforcer($rules, array_keys($rules), static::createStub(AppMcpPrivilegeProvider::class), $registry, $connection);
    }

    /**
     * @param array<string, list<string>> $existingIdsByVersion
     */
    private function enforcerWithVersions(array $existingIdsByVersion): McpToolPrivilegeEnforcer
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static fn (string $query, array $params): array => array_values(array_filter(
                array_map(static fn (string $bytes): string => Uuid::fromBytesToHex($bytes), $params['ids']),
                static fn (string $id): bool => \in_array($id, $existingIdsByVersion[Uuid::fromBytesToHex($params['version'])] ?? [], true),
            )),
        );

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($this->definition(true));

        return new McpToolPrivilegeEnforcer(
            ['tool' => [$this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload')]],
            ['tool'],
            static::createStub(AppMcpPrivilegeProvider::class),
            $registry,
            $connection,
        );
    }

    private function versionedEnforcer(string $versionId): McpToolPrivilegeEnforcer
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchFirstColumn')
            ->with(static::stringContains('`version_id` = :version'), static::callback(static fn (array $params): bool => $params['version'] === Uuid::fromHexToBytes($versionId)))
            ->willReturn([]);

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($this->definition(true));

        return new McpToolPrivilegeEnforcer(
            ['tool' => [$this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload')]],
            ['tool'],
            static::createStub(AppMcpPrivilegeProvider::class),
            $registry,
            $connection,
        );
    }

    private function enforcerWithoutIdLookup(?string $modeArgument = null): McpToolPrivilegeEnforcer
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($this->definition(false));

        return new McpToolPrivilegeEnforcer(
            ['tool' => [$this->rule(entityParam: 'entity', operations: ['create', 'update'], recordsArgument: 'payload', modeArgument: $modeArgument)]],
            ['tool'],
            static::createStub(AppMcpPrivilegeProvider::class),
            $registry,
            $connection,
        );
    }

    private function definition(bool $versioned): EntityDefinition
    {
        $definition = $versioned ? new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'product';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
                    (new VersionField())->addFlags(new PrimaryKey(), new Required()),
                ]);
            }

            public function isVersionAware(): bool
            {
                return true;
            }
        } : new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'product';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([(new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required())]);
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $definition;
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
        ?string $modeArgument = null,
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
            'modeArgument' => $modeArgument,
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
