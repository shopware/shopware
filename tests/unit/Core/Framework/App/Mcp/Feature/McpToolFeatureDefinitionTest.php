<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Mcp\Feature;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Feature\TranslatedString;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Mcp\Feature\McpToolConfig;
use Shopware\Core\Framework\App\Mcp\Feature\McpToolFeatureDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;
use Shopware\Tests\Unit\Core\Framework\App\AppFixture;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpToolFeatureDefinition::class)]
class McpToolFeatureDefinitionTest extends TestCase
{
    private McpToolFeatureDefinition $definition;

    protected function setUp(): void
    {
        $this->definition = new McpToolFeatureDefinition();
    }

    public function testType(): void
    {
        static::assertSame('mcp_tool', $this->definition->getType());
        static::assertSame(McpToolConfig::class, $this->definition->getConfigClass());
    }

    public function testAnAppWithoutMcpXmlDeclaresNothing(): void
    {
        static::assertSame([], $this->definition->fromApp(
            static::createStub(Manifest::class),
            new Filesystem(__DIR__),
            'en-GB',
        ));
    }

    public function testToolsAreReadFromMcpXml(): void
    {
        $configs = $this->definition->fromApp(
            static::createStub(Manifest::class),
            new Filesystem(__DIR__ . '/../../_fixtures'),
            'en-GB',
        );

        static::assertEquals([
            new McpToolConfig(
                'sync-orders',
                'https://app.example.com/mcp/sync-orders',
                ['order:read', 'order:update'],
                [
                    'since' => ['type' => 'string', 'description' => 'ISO date', 'required' => true],
                    'limit' => ['type' => 'integer'],
                ],
                new TranslatedString(['en-GB' => 'Sync Orders', 'de-DE' => 'Bestellungen synchronisieren']),
                new TranslatedString(['en-GB' => 'Imports new orders from the ERP', 'de-DE' => 'Importiert neue Bestellungen aus dem ERP']),
                null,
                true,
            ),
            new McpToolConfig(
                'stock-check',
                'https://app.example.com/mcp/stock-check',
                [],
                null,
                new TranslatedString(['en-GB' => 'Stock Check']),
                new TranslatedString([]),
                true,
            ),
        ], $configs);
    }

    public function testTheSystemLocaleGetsTheClosestDeclaredTranslation(): void
    {
        $configs = $this->definition->fromApp(
            static::createStub(Manifest::class),
            new Filesystem(__DIR__ . '/../../_fixtures'),
            'de-AT',
        );

        static::assertSame('Bestellungen synchronisieren', $configs[0]->label->forLocale('de-AT'));
        static::assertSame('Importiert neue Bestellungen aus dem ERP', $configs[0]->description->forLocale('de-AT'));
    }

    #[DoesNotPerformAssertions]
    public function testAToolMayRequirePrivilegesTheAppIsGranted(): void
    {
        $manifest = AppFixture::createManifest();
        $manifest->addPermissions(['order' => ['read', 'update']]);

        $this->definition->validate($this->declaredTools(), AppFixture::createInstallContext(AppFixture::createAppEntity(), $manifest));
    }

    public function testAToolMayNotRequireAPrivilegeTheAppIsNotGranted(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessageMatches('/requires "order:update" but it is not declared in <permissions>/');

        $manifest = AppFixture::createManifest();
        $manifest->addPermissions(['order' => ['read']]);

        $this->definition->validate($this->declaredTools(), AppFixture::createInstallContext(AppFixture::createAppEntity(), $manifest));
    }

    public function testAToolMayNotRequireAPrivilegeWhenTheAppDeclaresNoPermissions(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessageMatches('/requires "order:read" but it is not declared in <permissions>/');

        $this->definition->validate($this->declaredTools(), AppFixture::createInstallContext(AppFixture::createAppEntity(), AppFixture::createManifest()));
    }

    #[DoesNotPerformAssertions]
    public function testAToolWithoutRequiredPrivilegesIsAcceptedWhenTheAppDeclaresNoPermissions(): void
    {
        $tool = new McpToolConfig('stock-check', 'https://app.example.com/mcp/stock-check', [], null, new TranslatedString(['en-GB' => 'Stock Check']), new TranslatedString([]));

        $this->definition->validate([$tool], AppFixture::createInstallContext(AppFixture::createAppEntity(), AppFixture::createManifest()));
    }

    public function testAStoredToolIsReplacedByTheDeclaredOne(): void
    {
        $declared = new McpToolConfig(
            'sync-orders',
            'https://app.example.com/mcp/sync-orders',
            ['order:read'],
            ['since' => ['type' => 'string', 'required' => true]],
            new TranslatedString(['en-GB' => 'Sync Orders']),
            new TranslatedString(['en-GB' => 'Imports new orders from the ERP']),
            true,
            false,
        );

        $stored = new McpToolConfig('sync-orders', 'https://stale.example.com', [], null, new TranslatedString(['en-GB' => 'Old']), new TranslatedString([]));

        $payload = $this->definition->toPayload($declared, $stored);
        $hydrated = $this->definition->fromPayload($payload);

        static::assertEquals($declared, $hydrated);
    }

    public function testAnnotationFlagsAreOptionalAndStayUnsetWhenOmitted(): void
    {
        $configs = $this->fromXml('omitted');

        static::assertNull($configs[0]->readOnly);
        static::assertNull($configs[0]->destructive);
    }

    public function testAnnotationFlagsAcceptTheXmlBooleanLiterals(): void
    {
        $configs = $this->fromXml('xml-boolean-literals');

        static::assertTrue($configs[0]->readOnly);
        static::assertFalse($configs[0]->destructive);
        static::assertFalse($configs[1]->readOnly);
        static::assertTrue($configs[1]->destructive);
    }

    public function testAnnotationFlagsMustBeBooleans(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessageMatches('/read-only.*maybe/s');

        $this->fromXml('not-a-boolean');
    }

    public function testStoredToolsWithoutAnnotationFlagsStayUnset(): void
    {
        $tool = $this->definition->fromPayload([
            'name' => 'sync-orders',
            'url' => 'https://app.example.com/mcp/sync-orders',
            'requiredPrivileges' => ['order:read'],
        ]);

        static::assertNull($tool->readOnly);
        static::assertNull($tool->destructive);
    }

    public function testAReadOnlyToolMayRequireReadPrivileges(): void
    {
        $this->expectNotToPerformAssertions();

        $manifest = AppFixture::createManifest();
        $manifest->addPermissions(['order' => ['read'], 'product' => ['read']]);

        $this->definition->validate(
            [$this->tool(['order:read', 'product:read'], readOnly: true)],
            AppFixture::createInstallContext(AppFixture::createAppEntity(), $manifest),
        );
    }

    public function testAReadOnlyToolWithoutRequiredPrivilegesIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        $this->definition->validate(
            [$this->tool([], readOnly: true)],
            AppFixture::createInstallContext(AppFixture::createAppEntity(), AppFixture::createManifest()),
        );
    }

    public function testAToolThatIsNotReadOnlyMayRequireWritePrivileges(): void
    {
        $this->expectNotToPerformAssertions();

        $manifest = AppFixture::createManifest();
        $manifest->addPermissions(['order' => ['read', 'update']]);

        $this->definition->validate(
            [$this->tool(['order:read', 'order:update'], readOnly: false, destructive: true), $this->tool(['order:update'])],
            AppFixture::createInstallContext(AppFixture::createAppEntity(), $manifest),
        );
    }

    public function testAReadOnlyToolMayNotRequireAWritePrivilege(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessageMatches('/Tool "annotated" is marked read-only="true" but requires the non-read privilege\(s\) "order:update"/');

        $manifest = AppFixture::createManifest();
        $manifest->addPermissions(['order' => ['read', 'update']]);

        $this->definition->validate(
            [$this->tool(['order:read', 'order:update'], readOnly: true)],
            AppFixture::createInstallContext(AppFixture::createAppEntity(), $manifest),
        );
    }

    public function testAReadOnlyToolMayNotBeDestructive(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessageMatches('/Tool "annotated" is marked read-only="true" and destructive="true"/');

        $this->definition->validate(
            [$this->tool([], readOnly: true, destructive: true)],
            AppFixture::createInstallContext(AppFixture::createAppEntity(), AppFixture::createManifest()),
        );
    }

    public function testAToolThatOnlyAddsDataMayRequireCreateAndUpdatePrivileges(): void
    {
        $this->expectNotToPerformAssertions();

        $manifest = AppFixture::createManifest();
        $manifest->addPermissions(['product' => ['read', 'create', 'update']]);

        $this->definition->validate(
            [$this->tool(['product:read', 'product:create', 'product:update'], readOnly: false, destructive: false)],
            AppFixture::createInstallContext(AppFixture::createAppEntity(), $manifest),
        );
    }

    public function testAToolThatOnlyAddsDataMayNotRequireADeletePrivilege(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessageMatches('/Tool "annotated" is marked destructive="false" but requires the delete privilege\(s\) "product:delete"/');

        $manifest = AppFixture::createManifest();
        $manifest->addPermissions(['product' => ['read', 'delete']]);

        $this->definition->validate(
            [$this->tool(['product:read', 'product:delete'], destructive: false)],
            AppFixture::createInstallContext(AppFixture::createAppEntity(), $manifest),
        );
    }

    public function testAReadOnlyToolThatOnlyAddsDataMayNotRequireAWritePrivilege(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessageMatches('/requires the delete privilege\(s\) "product:delete".* is marked read-only="true" but requires the non-read privilege\(s\) "product:delete"/');

        $manifest = AppFixture::createManifest();
        $manifest->addPermissions(['product' => ['read', 'delete']]);

        $this->definition->validate(
            [$this->tool(['product:delete'], readOnly: true, destructive: false)],
            AppFixture::createInstallContext(AppFixture::createAppEntity(), $manifest),
        );
    }

    /**
     * @param list<string> $requiredPrivileges
     */
    private function tool(array $requiredPrivileges, ?bool $readOnly = null, ?bool $destructive = null): McpToolConfig
    {
        return new McpToolConfig(
            'annotated',
            'https://app.example.com/mcp/annotated',
            $requiredPrivileges,
            null,
            new TranslatedString(['en-GB' => 'Annotated']),
            new TranslatedString([]),
            $readOnly,
            $destructive,
        );
    }

    /**
     * @param string $fixture a directory below _fixtures/annotation-flags that holds a Resources/mcp.xml
     *
     * @return list<McpToolConfig>
     */
    private function fromXml(string $fixture): array
    {
        return $this->definition->fromApp(
            static::createStub(Manifest::class),
            new Filesystem(__DIR__ . '/_fixtures/annotation-flags/' . $fixture),
            'en-GB',
        );
    }

    /**
     * @return list<McpToolConfig>
     */
    private function declaredTools(): array
    {
        return $this->definition->fromApp(
            static::createStub(Manifest::class),
            new Filesystem(__DIR__ . '/../../_fixtures'),
            'en-GB',
        );
    }
}
