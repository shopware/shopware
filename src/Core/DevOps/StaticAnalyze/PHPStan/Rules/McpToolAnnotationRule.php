<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\StaticAnalyze\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Shopware\Core\Framework\Log\Package;

/**
 * Keeps the `readOnlyHint` and `destructiveHint` annotations of an MCP tool consistent with its privileges, which are
 * the ones of its `#[McpToolRequires]` attributes and the ones it checks with `requirePrivilege()` or
 * `requirePrivilegeResult()`:
 *
 * - A tool whose privileges are all `:read` privileges must state `readOnlyHint`.
 *   Without it, clients assume the tool may change data and ask the user before every call.
 *   `readOnlyHint: true` is the usual answer; an explicit `readOnlyHint: false` is accepted for a tool that changes
 *   session state or other data no privilege covers, such as a cart, which is not a DAL entity and has no privilege.
 * - A tool with `readOnlyHint: true` must not have a privilege that is not a `:read` privilege.
 *   Clients skip the confirmation for a read-only tool, so the hint must not promise more than the privileges allow.
 * - A tool with `destructiveHint: false` must not have a `:delete` privilege, conditional ones included.
 *   Other write privileges are not checked, because `:create` and `:update` also serve additive changes.
 *
 * A tool without privileges (`#[McpToolRequiresNoPrivilege]`) says nothing about reading or writing, so only the
 * readOnlyHint/destructiveHint conflict is checked for it. A privilege or an annotation the rule cannot read
 * statically, such as a constant or a variable instead of a literal, is skipped rather than guessed.
 * The same convention applies to app tools in `mcp.xml`, which McpToolFeatureDefinition checks when the app is installed.
 *
 * @implements Rule<InClassNode>
 *
 * @internal
 */
#[Package('framework')]
class McpToolAnnotationRule implements Rule
{
    private const MCP_TOOL_ATTRIBUTE = 'Mcp\Capability\Attribute\McpTool';

    private const TOOL_ANNOTATIONS_CLASS = 'Mcp\Schema\ToolAnnotations';

    private const MCP_TOOL_REQUIRES_ATTRIBUTE = 'Shopware\Core\Framework\Mcp\Attribute\McpToolRequires';

    private const HINT_TRUE = 'true';

    private const HINT_FALSE = 'false';

    private const MISSING = 'missing';

    private const UNREADABLE = 'unreadable';

    private const IDENTIFIER = 'shopware.mcpToolAnnotation';

    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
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

        $tool = $this->toolAttribute($class);
        if ($tool === null) {
            return [];
        }

        $className = $node->getClassReflection()->getName();
        $annotations = $this->toolAnnotations($tool);
        $readOnly = $this->hint($annotations, 'readOnlyHint');
        if ($readOnly === self::HINT_TRUE && $this->hint($annotations, 'destructiveHint') === self::HINT_TRUE) {
            return [
                RuleErrorBuilder::message(\sprintf(
                    'MCP tool %s is annotated readOnlyHint: true and destructiveHint: true. A tool that changes nothing cannot be destructive, remove one of the hints.',
                    $className,
                ))
                    ->identifier(self::IDENTIFIER)
                    ->line($tool->getStartLine())
                    ->build(),
            ];
        }

        $declared = $this->declaredPrivileges($class);
        $checked = $this->checkedPrivileges($class);
        if ($declared === null || $checked === null) {
            return [];
        }

        $privileges = array_values(array_unique([...$declared, ...$checked]));
        if ($privileges === []) {
            return [];
        }

        $deletePrivileges = array_values(array_filter($privileges, static fn (string $privilege): bool => str_ends_with($privilege, ':delete')));

        if ($deletePrivileges !== [] && $this->hint($annotations, 'destructiveHint') === self::HINT_FALSE) {
            return [
                RuleErrorBuilder::message(\sprintf(
                    'MCP tool %s is annotated destructiveHint: false but has the delete privilege(s) "%s". A tool that can remove records is destructive, set destructiveHint: true.',
                    $className,
                    implode('", "', $deletePrivileges),
                ))
                    ->identifier(self::IDENTIFIER)
                    ->line($tool->getStartLine())
                    ->build(),
            ];
        }

        if ($readOnly === self::UNREADABLE) {
            return [];
        }

        $writePrivileges = array_values(array_filter($privileges, static fn (string $privilege): bool => !str_ends_with($privilege, ':read')));

        if ($readOnly === self::HINT_TRUE && $writePrivileges !== []) {
            return [
                RuleErrorBuilder::message(\sprintf(
                    'MCP tool %s is annotated readOnlyHint: true but has the privilege(s) "%s" that are not read privileges. Either remove the privilege or set readOnlyHint: false, and add destructiveHint where it applies.',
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
                    'MCP tool %s has only read privileges but no readOnlyHint. Set readOnlyHint: true in the annotations of #[McpTool] when the tool changes nothing, or readOnlyHint: false explicitly when it changes session state or other data no privilege covers.',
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
     * The `ToolAnnotations` arguments of `#[McpTool]` by parameter name, an empty array when the tool has none
     * (also for `annotations: null`), or null when the annotations are not a literal `new ToolAnnotations(...)`.
     *
     * @return array<string, Arg>|null
     */
    private function toolAnnotations(Attribute $tool): ?array
    {
        $annotations = $this->argumentsByName($tool->args, self::MCP_TOOL_ATTRIBUTE)['annotations'] ?? null;
        if ($annotations === null || $this->isNull($annotations)) {
            return [];
        }

        $new = $annotations->value;
        if (!$new instanceof New_ || !$new->class instanceof Name || $new->class->toString() !== self::TOOL_ANNOTATIONS_CLASS) {
            return null;
        }

        return $this->argumentsByName($new->args, self::TOOL_ANNOTATIONS_CLASS);
    }

    /**
     * `null` sends no hint, so it counts as missing, like a tool without the argument or the annotations.
     *
     * @param array<string, Arg>|null $annotations
     *
     * @return self::HINT_TRUE|self::HINT_FALSE|self::MISSING|self::UNREADABLE
     */
    private function hint(?array $annotations, string $name): string
    {
        if ($annotations === null) {
            return self::UNREADABLE;
        }

        $hint = $annotations[$name] ?? null;
        if ($hint === null) {
            return self::MISSING;
        }

        if (!$hint->value instanceof ConstFetch) {
            return self::UNREADABLE;
        }

        return match ($hint->value->name->toLowerString()) {
            'true' => self::HINT_TRUE,
            'false' => self::HINT_FALSE,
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
            $arguments = $this->argumentsByName($requires->args, self::MCP_TOOL_REQUIRES_ATTRIBUTE);

            // `privilege: null` is the same as no privilege, the entity then comes from `entityParam`.
            $privilege = $arguments['privilege'] ?? null;
            if ($privilege !== null && !$this->isNull($privilege)) {
                if (!$privilege->value instanceof String_) {
                    return null;
                }

                $privileges[] = $privilege->value->value;

                continue;
            }

            $entity = $arguments['entityParam'] ?? null;
            $operations = $arguments['operations'] ?? null;
            if ($entity === null || $this->isNull($entity) || $operations === null || !$operations->value instanceof Array_) {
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
     * The privileges the tool checks itself with `requirePrivilege()` or `requirePrivilegeResult()`, or null when
     * one of them is not a literal. The first argument is the context, every further one a privilege.
     *
     * @return list<string>|null
     */
    private function checkedPrivileges(Class_ $class): ?array
    {
        $privileges = [];

        foreach (McpToolScopeResolver::requirePrivilegeCalls($class->stmts) as $call) {
            if ($call->isFirstClassCallable()) {
                return null;
            }

            foreach ($call->getArgs() as $index => $arg) {
                if ($arg->name instanceof Identifier ? $arg->name->toString() === 'context' : $index === 0) {
                    continue;
                }

                if ($arg->unpack || !$arg->value instanceof String_) {
                    return null;
                }

                $privileges[] = $arg->value->value;
            }
        }

        return $privileges;
    }

    private function isNull(Arg $arg): bool
    {
        return $arg->value instanceof ConstFetch && $arg->value->name->toLowerString() === 'null';
    }

    /**
     * The arguments of an attribute or `new` expression by the name of the constructor parameter they are passed to.
     * A positional argument is mapped to the parameter at its position, so the rule does not depend on the order
     * of the parameters, which other changes extend. An argument that maps to no parameter is dropped.
     *
     * @param array<Node> $args
     *
     * @return array<string, Arg>
     */
    private function argumentsByName(array $args, string $className): array
    {
        $parameterNames = [];
        if ($this->reflectionProvider->hasClass($className)) {
            $constructor = $this->reflectionProvider->getClass($className)->getConstructor();
            foreach ($constructor->getOnlyVariant()->getParameters() as $parameter) {
                $parameterNames[] = $parameter->getName();
            }
        }

        $byName = [];
        foreach ($args as $index => $arg) {
            if (!$arg instanceof Arg || $arg->unpack) {
                continue;
            }

            $name = $arg->name instanceof Identifier ? $arg->name->toString() : ($parameterNames[$index] ?? null);
            if ($name !== null) {
                $byName[$name] = $arg;
            }
        }

        return $byName;
    }
}
