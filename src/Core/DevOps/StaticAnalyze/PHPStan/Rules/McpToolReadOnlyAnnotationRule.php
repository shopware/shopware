<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\StaticAnalyze\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Shopware\Core\Framework\Log\Package;

/**
 * Keeps the `readOnlyHint` annotation of an MCP tool and its `#[McpToolRequires]` privileges consistent:
 *
 * - A tool whose declared privileges are all `:read` privileges must state `readOnlyHint`.
 *   Without it, clients assume the tool may change data and ask the user before every call.
 *   `readOnlyHint: true` is the usual answer; an explicit `readOnlyHint: false` is accepted for a tool that changes
 *   session state or other data no privilege covers, such as a cart, which is not a DAL entity and has no privilege.
 * - A tool with `readOnlyHint: true` must not declare a privilege that is not a `:read` privilege.
 *   Clients skip the confirmation for a read-only tool, so the hint must not promise more than the privileges allow.
 *
 * A tool without declared privileges (`#[McpToolRequiresNoPrivilege]`) says nothing about reading or writing, so
 * only the second check applies to it, and it has nothing to check. A declaration or an annotation the rule cannot
 * read statically, such as a constant or a variable instead of a literal, is skipped rather than guessed.
 * The same convention applies to app tools in `mcp.xml`, which McpToolFeatureDefinition checks when the app is installed.
 *
 * @implements Rule<InClassNode>
 *
 * @internal
 */
#[Package('framework')]
class McpToolReadOnlyAnnotationRule implements Rule
{
    private const MCP_TOOL_ATTRIBUTE = 'Mcp\Capability\Attribute\McpTool';

    private const TOOL_ANNOTATIONS_CLASS = 'Mcp\Schema\ToolAnnotations';

    private const MCP_TOOL_REQUIRES_ATTRIBUTE = 'Shopware\Core\Framework\Mcp\Attribute\McpToolRequires';

    private const READ_ONLY = 'read-only';

    private const NOT_READ_ONLY = 'not-read-only';

    private const MISSING = 'missing';

    private const UNREADABLE = 'unreadable';

    private const IDENTIFIER = 'shopware.mcpToolReadOnlyAnnotation';

    /**
     * Position of `readOnlyHint` in the constructor of `ToolAnnotations`.
     */
    private const READ_ONLY_HINT_POSITION = 1;

    /**
     * Position of `entityKey` in the constructor of `McpToolRequires`.
     */
    private const ENTITY_KEY_POSITION = 7;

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

        $privileges = $this->declaredPrivileges($class);
        $tool = $this->toolAttribute($class);
        if ($privileges === null || $privileges === [] || $tool === null) {
            return [];
        }

        $readOnly = $this->readOnlyHint($tool);
        if ($readOnly === self::UNREADABLE) {
            return [];
        }

        $className = $node->getClassReflection()->getName();
        $writePrivileges = array_values(array_filter($privileges, static fn (string $privilege): bool => !str_ends_with($privilege, ':read')));

        if ($readOnly === self::READ_ONLY && $writePrivileges !== []) {
            return [
                RuleErrorBuilder::message(\sprintf(
                    'MCP tool %s is annotated readOnlyHint: true but declares the privilege(s) "%s" that are not read privileges. Either remove the privilege or set readOnlyHint: false, and add destructiveHint where it applies.',
                    $className,
                    implode('", "', $writePrivileges),
                ))
                    ->identifier(self::IDENTIFIER)
                    ->line($tool->getStartLine())
                    ->build(),
            ];
        }

        if ($readOnly === self::MISSING && $writePrivileges === []) {
            return [
                RuleErrorBuilder::message(\sprintf(
                    'MCP tool %s declares only read privileges but no readOnlyHint. Set readOnlyHint: true in the annotations of #[McpTool] when the tool changes nothing, or readOnlyHint: false explicitly when it changes session state or other data no privilege covers.',
                    $className,
                ))
                    ->identifier(self::IDENTIFIER)
                    ->tip('Clients ask the user before every call of a tool that is not marked read-only. See src/Core/Framework/Mcp/Tool/AGENTS.md, "Tool annotations".')
                    ->line($tool->getStartLine())
                    ->build(),
            ];
        }

        return [];
    }

    /**
     * `#[McpTool]` on the class or on its own `__invoke()`. A tool that inherits `__invoke()` has no
     * attribute in this class node and is skipped.
     */
    private function toolAttribute(Class_ $class): ?Attribute
    {
        $attributes = McpToolScopeResolver::attributesOf($class->attrGroups, self::MCP_TOOL_ATTRIBUTE);
        if ($attributes !== []) {
            return $attributes[0];
        }

        foreach ($class->getMethods() as $method) {
            if ($method->name->toLowerString() !== '__invoke') {
                continue;
            }

            return $this->firstToolAttributeOf($method);
        }

        return null;
    }

    private function firstToolAttributeOf(ClassMethod $method): ?Attribute
    {
        return McpToolScopeResolver::attributesOf($method->attrGroups, self::MCP_TOOL_ATTRIBUTE)[0] ?? null;
    }

    /**
     * `readOnlyHint: null` sends no hint, so it counts as missing, like a tool without the argument or the annotations.
     *
     * @return self::READ_ONLY|self::NOT_READ_ONLY|self::MISSING|self::UNREADABLE
     */
    private function readOnlyHint(Attribute $tool): string
    {
        $annotations = $this->argument($tool->args, 'annotations', null);
        if ($annotations === null) {
            return self::MISSING;
        }

        $new = $annotations->value;
        if (!$new instanceof New_ || !$new->class instanceof Name || $new->class->toString() !== self::TOOL_ANNOTATIONS_CLASS) {
            return self::UNREADABLE;
        }

        $hint = $this->argument($new->args, 'readOnlyHint', self::READ_ONLY_HINT_POSITION);
        if ($hint === null) {
            return self::MISSING;
        }

        if (!$hint->value instanceof ConstFetch) {
            return self::UNREADABLE;
        }

        return match ($hint->value->name->toLowerString()) {
            'true' => self::READ_ONLY,
            'false' => self::NOT_READ_ONLY,
            'null' => self::MISSING,
            default => self::UNREADABLE,
        };
    }

    /**
     * The privileges of every `#[McpToolRequires]` on the class, or null when one of them is not a literal.
     *
     * @return list<string>|null
     */
    private function declaredPrivileges(Class_ $class): ?array
    {
        $privileges = [];

        foreach (McpToolScopeResolver::attributesOf($class->attrGroups, self::MCP_TOOL_REQUIRES_ATTRIBUTE) as $requires) {
            $privilege = $this->argument($requires->args, 'privilege', 0);
            if ($privilege !== null) {
                if (!$privilege->value instanceof String_) {
                    return null;
                }

                $privileges[] = $privilege->value->value;

                continue;
            }

            // The entity comes from one argument (`entityParam`) or from a key of each record (`entityKey`).
            $entity = $this->argument($requires->args, 'entityParam', 1)
                ?? $this->argument($requires->args, 'entityKey', self::ENTITY_KEY_POSITION);
            $operations = $this->argument($requires->args, 'operations', 2);
            if ($entity === null || $operations === null || !$operations->value instanceof Array_) {
                return null;
            }

            foreach ($operations->value->items as $item) {
                if (!$item->value instanceof String_) {
                    return null;
                }

                $privileges[] = '<entity>:' . $item->value->value;
            }
        }

        return $privileges;
    }

    /**
     * @param array<Node> $args
     */
    private function argument(array $args, string $name, ?int $position): ?Arg
    {
        foreach ($args as $index => $arg) {
            if (!$arg instanceof Arg) {
                continue;
            }

            if ($arg->name !== null ? $arg->name->toString() === $name : $index === $position) {
                return $arg;
            }
        }

        return null;
    }
}
