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

    private const TIP = 'Clients ask the user before every call of a tool that is not marked read-only. See src/Core/Framework/Mcp/Tool/AGENTS.md, "Tool annotations".';

    #[DataProvider('readToolsWithoutReadOnlyHint')]
    public function testToolWithOnlyReadPrivilegesMustStateReadOnlyHint(string $class, int $line): void
    {
        $this->analyse([__DIR__ . '/data/McpToolReadOnlyAnnotationRule/' . $class . '.php'], [
            [
                \sprintf(
                    'MCP tool %s%s declares only read privileges but no readOnlyHint. Set readOnlyHint: true in the annotations of #[McpTool] when the tool changes nothing, or readOnlyHint: false explicitly when it changes session state or other data no privilege covers.',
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
        yield 'no annotations' => ['ReadPrivilegeWithoutAnnotation', 8];
        yield 'readOnlyHint null' => ['ReadPrivilegeWithReadOnlyNull', 9];
        yield 'annotations without readOnlyHint' => ['ReadPrivilegeWithoutReadOnlyHint', 9];
        yield 'entity privilege with read operation' => ['DynamicReadPrivilegeWithoutAnnotation', 8];
        yield 'tool attribute on __invoke' => ['ReadPrivilegeOnInvokeWithoutAnnotation', 11];
        yield 'annotations null' => ['ReadPrivilegeWithAnnotationsNull', 8];
        yield 'positional annotations without readOnlyHint' => ['ReadPrivilegeWithPositionalToolArgumentsWithoutReadOnlyHint', 9];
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
                9,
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
        yield 'positional McpTool arguments' => ['ReadOnlyWithPositionalToolArgumentsAndWritePrivilege', 'product:update'];
        yield 'privilege null with entityParam' => ['ReadOnlyWithNullPrivilegeAndEntityParam', '<entity>:update'];
        yield 'positional privilege null with entityParam' => ['ReadOnlyWithPositionalNullPrivilegeAndEntityParam', '<entity>:update'];
        yield 'privilege that is not an entity privilege' => ['ReadOnlyWithAdditionalPrivilege', 'system:clear:cache'];
    }

    public function testReadOnlyToolMustNotBeDestructive(): void
    {
        $this->analyse([__DIR__ . '/data/McpToolReadOnlyAnnotationRule/ReadOnlyAndDestructive.php'], [
            [
                \sprintf(
                    'MCP tool %sReadOnlyAndDestructive is annotated readOnlyHint: true and destructiveHint: true. A tool that changes nothing cannot be destructive, remove one of the hints.',
                    self::FIXTURE_NAMESPACE,
                ),
                9,
            ],
        ]);
    }

    #[DataProvider('notDestructiveToolsWithDeletePrivilege')]
    public function testToolThatIsNotDestructiveMustNotDeclareADeletePrivilege(string $class, string $privileges): void
    {
        $this->analyse([__DIR__ . '/data/McpToolReadOnlyAnnotationRule/' . $class . '.php'], [
            [
                \sprintf(
                    'MCP tool %s%s is annotated destructiveHint: false but declares the delete privilege(s) "%s". A tool that can remove records is destructive, set destructiveHint: true.',
                    self::FIXTURE_NAMESPACE,
                    $class,
                    $privileges,
                ),
                9,
            ],
        ]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notDestructiveToolsWithDeletePrivilege(): iterable
    {
        yield 'conditional delete' => ['NotDestructiveWithConditionalDeletePrivilege', 'product:delete'];
        yield 'entity privilege with delete operation' => ['NotDestructiveWithDynamicDeletePrivilege', '<entity>:delete'];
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
        yield 'read privileges, explicitly not read-only' => ['ReadPrivilegeWithReadOnlyFalse'];
        yield 'positional McpTool arguments, read-only' => ['ReadPrivilegeWithPositionalToolArgumentsReadOnly'];
        yield 'read-only and explicitly not destructive' => ['ReadOnlyAndNotDestructive'];
        yield 'positional annotations, read-only' => ['ReadOnlyWithPositionalAnnotations'];
        yield 'read and write privileges, not read-only' => ['WriteToolNotReadOnly'];
        yield 'write privilege without annotations' => ['WriteToolWithoutAnnotation'];
        yield 'create and update privileges, not destructive' => ['NotDestructiveWithCreateAndUpdatePrivileges'];
        yield 'no privileges' => ['NoPrivilegeTool'];
        yield 'no privileges, read-only' => ['NoPrivilegeToolMarkedReadOnly'];
        yield 'tool attribute on __invoke, read-only' => ['ReadPrivilegeOnInvokeAnnotatedReadOnly'];
        yield 'annotations that are not a literal' => ['AnnotationsFromConstant'];
        yield 'readOnlyHint that is not a literal' => ['ReadOnlyHintFromConstant'];
        yield 'privilege that is not a literal' => ['PrivilegeFromConstant'];
    }

    protected function getRule(): Rule
    {
        return new McpToolReadOnlyAnnotationRule(self::createReflectionProvider());
    }
}
