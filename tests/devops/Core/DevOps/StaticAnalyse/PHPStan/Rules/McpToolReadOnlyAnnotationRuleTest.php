<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\DevOps\StaticAnalyze\PHPStan\Rules\McpToolReadOnlyAnnotationRule;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @extends RuleTestCase<McpToolReadOnlyAnnotationRule>
 */
#[Package('framework')]
class McpToolReadOnlyAnnotationRuleTest extends RuleTestCase
{
    private const FIXTURE_NAMESPACE = 'Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolReadOnlyAnnotationRule\\';

    private const TIP = 'Clients ask the user before calling a tool that is not marked read-only. See src/Core/Framework/Mcp/Tool/AGENTS.md, "Tool annotations".';

    #[DataProvider('readToolsWithoutReadOnlyHint')]
    public function testToolWithOnlyReadPrivilegesMustBeReadOnly(string $class, int $line): void
    {
        $this->analyse([__DIR__ . '/data/McpToolReadOnlyAnnotationRule/' . $class . '.php'], [
            [
                \sprintf(
                    'MCP tool %s%s declares only read privileges, so it must be annotated readOnlyHint: true. Add annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false) to #[McpTool].',
                    self::FIXTURE_NAMESPACE,
                    $class,
                ),
                $line,
                self::TIP,
            ],
        ]);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function readToolsWithoutReadOnlyHint(): iterable
    {
        yield 'no annotations' => ['ReadPrivilegeWithoutAnnotation', 10];
        yield 'readOnlyHint false' => ['ReadPrivilegeWithReadOnlyFalse', 10];
        yield 'annotations without readOnlyHint' => ['ReadPrivilegeWithoutReadOnlyHint', 10];
        yield 'entity privilege with read operation' => ['DynamicReadPrivilegeWithoutAnnotation', 10];
        yield 'tool attribute on __invoke' => ['ReadPrivilegeOnInvokeWithoutAnnotation', 13];
    }

    #[DataProvider('readOnlyToolsWithWritePrivilege')]
    public function testReadOnlyToolMustNotDeclareAWritePrivilege(string $class, string $privileges): void
    {
        $this->analyse([__DIR__ . '/data/McpToolReadOnlyAnnotationRule/' . $class . '.php'], [
            [
                \sprintf(
                    'MCP tool %s%s is annotated readOnlyHint: true but declares the privilege(s) "%s" that are not read privileges. Either remove the privilege or set readOnlyHint: false, and add destructiveHint where it applies.',
                    self::FIXTURE_NAMESPACE,
                    $class,
                    $privileges,
                ),
                10,
            ],
        ]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function readOnlyToolsWithWritePrivilege(): iterable
    {
        yield 'read and update' => ['ReadOnlyWithWritePrivilege', 'product:update'];
        yield 'conditional update' => ['ReadOnlyWithConditionalWritePrivilege', 'theme:update'];
        yield 'entity privilege with write operations' => ['ReadOnlyWithDynamicWritePrivilege', '<entity>:create", "<entity>:update'];
        yield 'entity named by each record' => ['ReadOnlyWithRecordEntityWritePrivilege', '<entity>:update'];
        yield 'privilege that is not an entity privilege' => ['ReadOnlyWithAdditionalPrivilege', 'system:clear:cache'];
    }

    #[DataProvider('consistentTools')]
    public function testConsistentToolsPass(string $class): void
    {
        $this->analyse([__DIR__ . '/data/McpToolReadOnlyAnnotationRule/' . $class . '.php'], []);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function consistentTools(): iterable
    {
        yield 'read privileges, read-only' => ['ReadPrivilegesAnnotatedReadOnly'];
        yield 'positional annotations, read-only' => ['ReadOnlyWithPositionalAnnotations'];
        yield 'read and write privileges, not read-only' => ['WriteToolNotReadOnly'];
        yield 'write privilege without annotations' => ['WriteToolWithoutAnnotation'];
        yield 'no privileges' => ['NoPrivilegeTool'];
        yield 'no privileges, read-only' => ['NoPrivilegeToolMarkedReadOnly'];
        yield 'tool attribute on __invoke, read-only' => ['ReadPrivilegeOnInvokeAnnotatedReadOnly'];
        yield 'annotations that are not a literal' => ['AnnotationsFromConstant'];
        yield 'readOnlyHint that is not a literal' => ['ReadOnlyHintFromConstant'];
        yield 'privilege that is not a literal' => ['PrivilegeFromConstant'];
    }

    protected function getRule(): Rule
    {
        return new McpToolReadOnlyAnnotationRule();
    }
}
