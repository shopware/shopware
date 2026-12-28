<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\StaticAnalyze\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Symfony\ServiceMap;
use Shopware\Core\Framework\Log\Package;

/**
 * Reports Admin API MCP tools that declare neither `#[McpToolRequires]` nor the explicit opt-out
 * `#[McpToolRequiresNoPrivilege]`, or both of them. `#[McpToolRequires]` is enforced by the tool
 * executor before the tool runs, and `debug:mcp`, `/api/_action/mcp/tools` and the integration allowlist show it
 * to operators, so a tool without it is not checked at all; the opt-out makes that a reviewed decision instead
 * of an omission. A subclass that declares neither attribute but inherits one from an ancestor is not reported,
 * as McpToolAnalysisCompilerPass applies the ancestor's declaration to it.
 * A tool with the opt-out, declared or inherited, that still calls `requirePrivilege()` or `requirePrivilegeResult()`
 * on itself is reported as well, because it does need the privilege it checks.
 *
 * Which server a tool belongs to comes from the container, see McpToolScopeResolver. A tool that is
 * also registered on the Store API server is checked by McpStoreApiToolAdminAclRule as well.
 *
 * @implements Rule<InClassNode>
 *
 * @internal
 */
#[Package('framework')]
class McpAdminToolRequiresPrivilegeRule implements Rule
{
    private const MCP_TOOL_REQUIRES_ATTRIBUTE = 'Shopware\Core\Framework\Mcp\Attribute\McpToolRequires';

    private const MCP_TOOL_REQUIRES_NO_PRIVILEGE_ATTRIBUTE = 'Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege';

    private const IDENTIFIER = 'shopware.mcpAdminToolMissingRequires';

    private readonly McpToolScopeResolver $scopeResolver;

    public function __construct(ServiceMap $serviceMap)
    {
        $this->scopeResolver = new McpToolScopeResolver($serviceMap);
    }

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getOriginalNode();
        if (!$class instanceof Class_ || $class->isAbstract() || !McpToolScopeResolver::isMcpTool($node->getClassReflection())) {
            return [];
        }

        $className = $node->getClassReflection()->getName();
        if (!$this->scopeResolver->hasScope($className, McpToolScopeResolver::ADMIN_API)) {
            return [];
        }

        $requires = McpToolScopeResolver::attributesOf($class->attrGroups, self::MCP_TOOL_REQUIRES_ATTRIBUTE);
        $noPrivilege = McpToolScopeResolver::attributesOf($class->attrGroups, self::MCP_TOOL_REQUIRES_NO_PRIVILEGE_ATTRIBUTE);

        if ($requires !== [] && $noPrivilege !== []) {
            return [
                RuleErrorBuilder::message(\sprintf(
                    'Admin API MCP tool %s must not declare both #[McpToolRequires] and #[McpToolRequiresNoPrivilege]. Keep the one that is true.',
                    $className,
                ))
                    ->identifier(self::IDENTIFIER)
                    ->line($noPrivilege[0]->getStartLine())
                    ->build(),
            ];
        }

        $inherited = $requires === [] && $noPrivilege === [] ? self::inheritedDeclaration($node->getClassReflection()) : null;

        if ($noPrivilege !== [] || $inherited === self::MCP_TOOL_REQUIRES_NO_PRIVILEGE_ATTRIBUTE) {
            $calls = McpToolScopeResolver::requirePrivilegeCalls($class->stmts);
            if ($calls === []) {
                return [];
            }

            return [
                RuleErrorBuilder::message(\sprintf(
                    'Admin API MCP tool %s %s #[McpToolRequiresNoPrivilege] but calls %s(). Declare the privileges it checks with #[McpToolRequires] instead.',
                    $className,
                    $noPrivilege !== [] ? 'declares' : 'inherits',
                    $calls[0]->name instanceof Identifier ? $calls[0]->name->toString() : 'requirePrivilege',
                ))
                    ->identifier(self::IDENTIFIER)
                    ->line($calls[0]->getStartLine())
                    ->build(),
            ];
        }

        if ($requires !== [] || $inherited !== null) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Admin API MCP tool %s must declare the ACL privileges it needs with #[McpToolRequires] on the class, or #[McpToolRequiresNoPrivilege] if it needs none. The tool executor enforces them before the tool runs, and operators and the integration allowlist read them from there.',
                $className,
            ))
                ->identifier(self::IDENTIFIER)
                ->tip('Both attributes are enforced by the tool executor before the tool runs. The DAL still checks the ACL of every repository operation on top.')
                ->build(),
        ];
    }

    /**
     * The compiler pass applies the declaration of the nearest ancestor to a subclass that declares neither attribute.
     *
     * @return self::MCP_TOOL_REQUIRES_ATTRIBUTE|self::MCP_TOOL_REQUIRES_NO_PRIVILEGE_ATTRIBUTE|null
     */
    private static function inheritedDeclaration(ClassReflection $class): ?string
    {
        foreach ($class->getParents() as $parent) {
            $native = $parent->getNativeReflection();
            // #[McpToolRequires] first, like the compiler pass, for an ancestor that declares both.
            if ($native->getAttributes(self::MCP_TOOL_REQUIRES_ATTRIBUTE) !== []) {
                return self::MCP_TOOL_REQUIRES_ATTRIBUTE;
            }

            if ($native->getAttributes(self::MCP_TOOL_REQUIRES_NO_PRIVILEGE_ATTRIBUTE) !== []) {
                return self::MCP_TOOL_REQUIRES_NO_PRIVILEGE_ATTRIBUTE;
            }
        }

        return null;
    }
}
