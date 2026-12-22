<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules;

use PHPStan\Rules\Rule;
use PHPStan\Symfony\XmlServiceMapFactory;
use PHPStan\Testing\RuleTestCase;
use Shopware\Core\DevOps\StaticAnalyze\PHPStan\Rules\McpAdminToolRequiresPrivilegeRule;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @extends RuleTestCase<McpAdminToolRequiresPrivilegeRule>
 */
#[Package('framework')]
class McpAdminToolRequiresPrivilegeRuleTest extends RuleTestCase
{
    private const FIXTURE_NAMESPACE = 'Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpAdminToolRequiresPrivilegeRule\\';

    private const TIP = 'Both attributes are enforced by the tool executor before the tool runs. The DAL still checks the ACL of every repository operation on top.';

    public function testAdminToolWithoutRequiresFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolWithoutRequires.php'], [
            [$this->message('AdminToolWithoutRequires'), 7, self::TIP],
        ]);
    }

    public function testAliasedToolAttributeWithoutRequiresFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolWithAliasedToolWithoutRequires.php'], [
            [$this->message('AdminToolWithAliasedToolWithoutRequires'), 7, self::TIP],
        ]);
    }

    public function testAliasedRequiresAttributePasses(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolWithAliasedRequires.php'], []);
    }

    public function testToolDeclaredOnInvokeFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolWithoutRequiresOnInvoke.php'], [
            [$this->message('AdminToolWithoutRequiresOnInvoke'), 7, self::TIP],
        ]);
    }

    public function testToolInheritingAttributedInvokeFromAbstractBaseFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolInheritingToolInvoke.php'], [
            [$this->message('AdminToolInheritingToolInvoke'), 5, self::TIP],
        ]);
    }

    public function testToolUsingTraitWithAttributedInvokeFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolUsingToolInvokeTrait.php'], [
            [$this->message('AdminToolUsingToolInvokeTrait'), 5, self::TIP],
        ]);
    }

    public function testToolRegisteredUnderAnotherServiceIdFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolRegisteredUnderServiceId.php'], [
            [$this->message('AdminToolRegisteredUnderServiceId'), 7, self::TIP],
        ]);
    }

    public function testAdminToolWithRequiresPasses(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolWithRequires.php'], []);
    }

    public function testSubclassInheritingRequiresFromItsParentPasses(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolInheritingRequires.php'], []);
    }

    public function testSubclassInheritingNoPrivilegeOptOutPasses(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolInheritingNoPrivilege.php'], []);
    }

    public function testSubclassInheritingNoPrivilegeOptOutWithRequirePrivilegeCallFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolInheritingNoPrivilegeCallingRequirePrivilege.php'], [[
            'Admin API MCP tool ' . self::FIXTURE_NAMESPACE . 'AdminToolInheritingNoPrivilegeCallingRequirePrivilege inherits #[McpToolRequiresNoPrivilege] but calls requirePrivilege(). Declare the privileges it checks with #[McpToolRequires] instead.',
            13,
        ]]);
    }

    public function testSubclassOfAnAncestorWithBothAttributesInheritsTheRequires(): void
    {
        // The compiler pass applies the #[McpToolRequires] of such an ancestor, so the call checks a declared privilege.
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolInheritingRequiresAndNoPrivilegeCallingRequirePrivilege.php'], []);
    }

    public function testStoreApiToolIsNotChecked(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/StoreApiToolWithoutRequires.php'], []);
    }

    public function testToolUnknownToTheContainerIsNotChecked(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/UnregisteredToolWithoutRequires.php'], []);
    }

    public function testAdminToolWithNoPrivilegeOptOutPasses(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolWithNoPrivilege.php'], []);
    }

    public function testNoPrivilegeOptOutWithRequirePrivilegeCallFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolWithNoPrivilegeCallingRequirePrivilege.php'], [[
            'Admin API MCP tool ' . self::FIXTURE_NAMESPACE . 'AdminToolWithNoPrivilegeCallingRequirePrivilege declares #[McpToolRequiresNoPrivilege] but calls requirePrivilege(). Declare the privileges it checks with #[McpToolRequires] instead.',
            16,
        ]]);
    }

    public function testAdminToolWithRequiresAndNoPrivilegeOptOutFails(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/AdminToolWithRequiresAndNoPrivilege.php'], [[
            'Admin API MCP tool ' . self::FIXTURE_NAMESPACE . 'AdminToolWithRequiresAndNoPrivilege must not declare both #[McpToolRequires] and #[McpToolRequiresNoPrivilege]. Keep the one that is true.',
            11,
        ]]);
    }

    public function testToolRegisteredOnBothServersIsCheckedAsAdminApiTool(): void
    {
        $this->analyse([__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/DualScopeToolWithoutRequires.php'], [
            [$this->message('DualScopeToolWithoutRequires'), 7, self::TIP],
        ]);
    }

    public function testCoreToolWithNoPrivilegeOptOutPasses(): void
    {
        $this->analyse([__DIR__ . '/../../../../../../../src/Core/Framework/Mcp/Tool/EntitySchemaTool.php'], []);
    }

    protected function getRule(): Rule
    {
        /** @phpstan-ignore phpstanApi.constructor */
        $factory = new XmlServiceMapFactory(__DIR__ . '/data/McpAdminToolRequiresPrivilegeRule/services.xml');

        /** @phpstan-ignore phpstanApi.method */
        return new McpAdminToolRequiresPrivilegeRule($factory->create());
    }

    private function message(string $class): string
    {
        return \sprintf(
            'Admin API MCP tool %s%s must declare the ACL privileges it needs with #[McpToolRequires] on the class, or #[McpToolRequiresNoPrivilege] if it needs none. The tool executor enforces them before the tool runs, and operators and the integration allowlist read them from there.',
            self::FIXTURE_NAMESPACE,
            $class,
        );
    }
}
