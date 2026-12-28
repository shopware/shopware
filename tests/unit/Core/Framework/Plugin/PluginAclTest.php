<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\KernelPluginCollection;
use Shopware\Core\Framework\Plugin\Subscriber\PluginAclPrivilegesSubscriber;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PluginAclPrivilegesSubscriber::class)]
class PluginAclTest extends TestCase
{
    private const PLUGINS_NAMESPACE = 'SwagTestPluginAcl';

    private const PLUGIN_ACL_PRODUCT_VIEWER = 'SwagTestPluginAclProductViewer';
    private const PLUGIN_ACL_PRODUCT_WRITER = 'SwagTestPluginAclProductWriter';
    private const PLUGIN_ACL_PRODUCT_VIEWER_ADDITIONAL = 'SwagTestPluginAclAdditionalProductViewer';
    private const PLUGIN_ACL_OPEN_TO_ALL = 'SwagTestPluginAclOpenToAllRead';

    private const PLUGINS_TO_LOAD = [
        self::PLUGIN_ACL_PRODUCT_VIEWER,
        self::PLUGIN_ACL_PRODUCT_WRITER,
        self::PLUGIN_ACL_PRODUCT_VIEWER_ADDITIONAL,
        self::PLUGIN_ACL_OPEN_TO_ALL,
    ];

    /**
     * @var Plugin[]
     */
    private array $plugins = [];

    private string $testPluginBaseDir;

    private PluginAclPrivilegesSubscriber $pluginAclSubscriber;

    protected function setUp(): void
    {
        $this->testPluginBaseDir = __DIR__ . '/../../../../../tests/integration/Core/Framework/Plugin/_fixtures/plugins/' . self::PLUGINS_NAMESPACE;

        foreach (self::PLUGINS_TO_LOAD as $pluginToLoad) {
            require_once $this->testPluginBaseDir . '/src/' . $pluginToLoad . '.php';
        }

        $pluginCollection = static::createStub(KernelPluginCollection::class);

        $pluginCollection
            ->method('getActives')
            ->willReturnCallback(fn (): array => array_filter($this->plugins, static fn (Plugin $plugin): bool => $plugin->isActive()));

        $this->pluginAclSubscriber = new PluginAclPrivilegesSubscriber($pluginCollection);
    }

    public function testAclPluginDeactivated(): void
    {
        $this->deactivatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);

        $aclRoles = [$this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read'])];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedAclRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedAclRole);

        static::assertSame(['product.viewer', 'product:read'], $enrichedAclRole->getPrivileges());
    }

    public function testAclPluginActivated(): void
    {
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);

        $aclRoles = [$this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read'])];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedAclRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedAclRole);

        static::assertSame(['product.viewer', 'product:read', 'swag_demo_data:read'], $enrichedAclRole->getPrivileges());
    }

    public function testAclPluginSubscriberAssociativeArray(): void
    {
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);

        $aclRoles = [$this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read'])];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedAclRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedAclRole);

        static::assertSame($enrichedAclRole->getPrivileges(), array_values($enrichedAclRole->getPrivileges()));
    }

    public function testAclPluginOpenToAllDeactivated(): void
    {
        $this->deactivatePlugin(self::PLUGIN_ACL_OPEN_TO_ALL);

        $aclRoles = [$this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read'])];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedAclRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedAclRole);

        static::assertSame(['product.viewer', 'product:read'], $enrichedAclRole->getPrivileges());
    }

    public function testAclPluginOpenToAllActivated(): void
    {
        $this->activatePlugin(self::PLUGIN_ACL_OPEN_TO_ALL);

        $aclRoles = [$this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read'])];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedAclRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedAclRole);

        static::assertSame(['product.viewer', 'product:read', 'open_to_all:read'], $enrichedAclRole->getPrivileges());
    }

    public function testAclPluginOtherRolesUnaffected(): void
    {
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);

        $aclRoles = [
            $this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read']),
            $this->getAclRoleMock('pluginAclTestProductWriter', ['product.writer', 'product:write']),
        ];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedAclRole = $event->getEntities()[1];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedAclRole);

        static::assertSame(['product.writer', 'product:write'], $enrichedAclRole->getPrivileges());
    }

    public function testAclPluginCycle(): void
    {
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);

        $aclRoles = [
            $this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read']),
            $this->getAclRoleMock('pluginAclTestProductWriter', ['product.writer', 'product:write']),
        ];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedAclRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedAclRole);

        static::assertSame(['product.viewer', 'product:read', 'swag_demo_data:read'], $enrichedAclRole->getPrivileges());

        $this->deactivatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);

        $aclRoles = [
            $this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read']),
            $this->getAclRoleMock('pluginAclTestProductWriter', ['product.writer', 'product:write']),
        ];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedAclRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedAclRole);

        static::assertSame(['product.viewer', 'product:read'], $enrichedAclRole->getPrivileges());
    }

    public function testAclPluginsMultipleActivated(): void
    {
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_WRITER);

        $aclRoles = [
            $this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read']),
            $this->getAclRoleMock('pluginAclTestProductWriter', ['product.writer', 'product:write']),
        ];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedReaderRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedReaderRole);

        $enrichedWriterRole = $event->getEntities()[1];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedWriterRole);

        static::assertSame(['product.viewer', 'product:read', 'swag_demo_data:read'], $enrichedReaderRole->getPrivileges());
        static::assertSame(['product.writer', 'product:write', 'swag_demo_data:write'], $enrichedWriterRole->getPrivileges());
    }

    public function testAclPluginsMultiplePluginsSamePrivileges(): void
    {
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER_ADDITIONAL);

        $aclRoles = [$this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read'])];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedRole);

        static::assertSame(['product.viewer', 'product:read', 'swag_demo_data:read'], $enrichedRole->getPrivileges());
    }

    public function testAclPluginsMultiplePluginsSamePrivilegesOneDeactivated(): void
    {
        $this->activatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER);
        $this->deactivatePlugin(self::PLUGIN_ACL_PRODUCT_VIEWER_ADDITIONAL);

        $aclRoles = [$this->getAclRoleMock('pluginAclTestProductViewer', ['product.viewer', 'product:read'])];

        $event = new EntityLoadedEvent(
            static::createStub(AclRoleDefinition::class),
            $aclRoles,
            Context::createDefaultContext()
        );

        $this->pluginAclSubscriber->onAclRoleLoaded($event);

        $enrichedRole = $event->getEntities()[0];
        static::assertInstanceOf(AclRoleEntity::class, $enrichedRole);

        static::assertSame(['product.viewer', 'product:read', 'swag_demo_data:read'], $enrichedRole->getPrivileges());
    }

    /**
     * @param array<string> $privileges
     */
    private function getAclRoleMock(string $name, array $privileges): AclRoleEntity
    {
        return (new AclRoleEntity())->assign(
            [
                'id' => Uuid::randomHex(),
                'name' => $name,
                'privileges' => $privileges,
            ]
        );
    }

    private function activatePlugin(string $pluginName): void
    {
        $class = '\\' . self::PLUGINS_NAMESPACE . '\\' . $pluginName;
        $plugin = new $class(true, $this->testPluginBaseDir);

        static::assertInstanceOf(Plugin::class, $plugin);

        $this->plugins[$pluginName] = $plugin;
    }

    private function deactivatePlugin(string $pluginName): void
    {
        $class = '\\' . self::PLUGINS_NAMESPACE . '\\' . $pluginName;
        $plugin = new $class(false, $this->testPluginBaseDir);

        static::assertInstanceOf(Plugin::class, $plugin);

        $this->plugins[$pluginName] = $plugin;
    }
}
