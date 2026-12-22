<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Scenario;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\AclCriteriaValidator;
use Shopware\Core\Framework\Api\ApiDefinition\FieldConstraintResolver;
use Shopware\Core\Framework\Api\Serializer\JsonEntityEncoder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
use Shopware\Core\Framework\Mcp\Tool\EntityAggregateTool;
use Shopware\Core\Framework\Mcp\Tool\EntityReadTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySchemaTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySearchTool;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
use Shopware\Core\Framework\Mcp\Tool\OrderStateTool;
use Shopware\Core\Framework\Mcp\Tool\StateTransitionTool;
use Shopware\Core\Framework\Mcp\Tool\SystemConfigReadTool;
use Shopware\Core\Framework\Mcp\Tool\SystemConfigWriteTool;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * @internal
 */
#[Package('framework')]
abstract class McpScenarioTestCase extends TestCase
{
    use BasicTestDataBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    protected EntitySearchTool $entitySearchTool;

    protected EntityAggregateTool $entityAggregateTool;

    protected EntitySchemaTool $entitySchemaTool;

    protected EntityReadTool $entityReadTool;

    protected EntityUpsertTool $entityUpsertTool;

    protected SystemConfigReadTool $systemConfigReadTool;

    protected SystemConfigWriteTool $systemConfigWriteTool;

    protected OrderStateTool $orderStateTool;

    protected StateTransitionTool $stateTransitionTool;

    protected function setUp(): void
    {
        $container = static::getContainer();
        $registry = $container->get(DefinitionInstanceRegistry::class);

        $criteriaBuilder = $container->get(RequestCriteriaBuilder::class);
        \assert($criteriaBuilder instanceof RequestCriteriaBuilder);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        $encoder = $container->get(JsonEntityEncoder::class);
        \assert($encoder instanceof JsonEntityEncoder);

        $criteriaValidator = $container->get(AclCriteriaValidator::class);
        \assert($criteriaValidator instanceof AclCriteriaValidator);

        $this->entitySearchTool = new EntitySearchTool($registry, $criteriaBuilder, $contextProvider, $encoder, $criteriaValidator);
        $this->entityAggregateTool = new EntityAggregateTool($registry, $criteriaBuilder, $contextProvider, $criteriaValidator);
        $this->entitySchemaTool = new EntitySchemaTool($registry, $container->get(FieldConstraintResolver::class), $contextProvider);
        $this->entityReadTool = new EntityReadTool($registry, $criteriaBuilder, $contextProvider, $encoder, $criteriaValidator);

        $connection = $container->get(Connection::class);
        \assert($connection instanceof Connection);
        $payloadValidator = $container->get(McpWritePayloadValidator::class);
        \assert($payloadValidator instanceof McpWritePayloadValidator);
        $this->entityUpsertTool = new EntityUpsertTool($registry, $contextProvider, $connection, $payloadValidator, $container->get(McpRecordExistence::class), $container->get('event_dispatcher'));

        $systemConfigService = $container->get(SystemConfigService::class);
        \assert($systemConfigService instanceof SystemConfigService);
        $this->systemConfigReadTool = new SystemConfigReadTool($systemConfigService);
        $this->systemConfigWriteTool = new SystemConfigWriteTool($systemConfigService);

        $stateMachineRegistry = $container->get(StateMachineRegistry::class);
        \assert($stateMachineRegistry instanceof StateMachineRegistry);
        $stateTransitions = new McpStateTransitionService($stateMachineRegistry);
        $this->orderStateTool = new OrderStateTool($registry, $contextProvider, $stateTransitions, $container->get(McpToolErrorMapper::class));
        $this->stateTransitionTool = new StateTransitionTool($registry, $contextProvider, $stateTransitions, $container->get(McpToolErrorMapper::class));
    }

    protected function assertToolSucceeded(McpToolResult $output): McpToolResult
    {
        static::assertFalse($output->isError(), 'Tool call failed: ' . $output->error?->message);

        return $output;
    }

    protected function assertToolFailed(McpToolResult $output): McpToolError
    {
        static::assertTrue($output->isError());

        return $output->error;
    }
}
