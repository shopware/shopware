<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Telemetry;

use Mcp\Capability\RegistryInterface;
use Mcp\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Telemetry\McpOperationTelemetrySubscriber;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * The MCP metrics only name the tools and error codes their labels list, everything else is folded into a bucket.
 * A core tool or an `McpToolError` code added without extending `telemetry.yaml` would silently be counted in that
 * bucket, so these tests compare the label values with what core registers.
 *
 * @internal
 */
#[Package('framework')]
class McpTelemetryLabelValuesTest extends TestCase
{
    use KernelTestBehaviour;

    #[DataProvider('toolMetrics')]
    public function testEveryCoreToolIsAToolLabelValue(string $metric): void
    {
        $allowed = $this->labelValues($metric, 'tool');
        $checked = 0;

        foreach (['admin', 'store_api'] as $server) {
            $registry = $this->registry($server);

            foreach ($registry->getTools()->references as $tool) {
                $handler = $registry->getTool($tool->name)->handler;
                if (!\is_array($handler) || !\is_string($handler[0]) || !(str_starts_with($handler[0], 'Shopware\\Core\\') || str_starts_with($handler[0], 'Shopware\\Storefront\\'))) {
                    continue;
                }

                ++$checked;
                static::assertContains($tool->name, $allowed, \sprintf('The core tool "%s" is missing from the `tool` label of "%s" in telemetry.yaml.', $tool->name, $metric));
            }
        }

        static::assertGreaterThan(0, $checked);
    }

    public static function toolMetrics(): \Generator
    {
        yield 'duration' => [McpOperationTelemetrySubscriber::DURATION_METRIC];
        yield 'error count' => [McpOperationTelemetrySubscriber::ERROR_METRIC];
    }

    public function testEveryMcpToolErrorCodeIsAnErrorTypeLabelValue(): void
    {
        $allowed = $this->labelValues(McpOperationTelemetrySubscriber::ERROR_METRIC, 'error_type');
        $codes = (new \ReflectionClass(McpToolError::class))->getConstants();
        static::assertNotEmpty($codes);

        foreach ($codes as $name => $code) {
            static::assertContains($code, $allowed, \sprintf('The error code McpToolError::%s is missing from the `error_type` label in telemetry.yaml.', $name));
        }
    }

    /**
     * @return list<mixed>
     */
    private function labelValues(string $metric, string $label): array
    {
        $definitions = static::getContainer()->getParameter('shopware.telemetry.metrics.definitions');
        static::assertIsArray($definitions);
        $definition = $definitions[$metric] ?? null;
        static::assertIsArray($definition);
        $labels = $definition['labels'] ?? null;
        static::assertIsArray($labels);
        $values = $labels[$label] ?? null;
        static::assertIsArray($values);

        return array_values(array_merge($values['allowed_values'] ?? [], $values['add_allowed_values'] ?? []));
    }

    /**
     * The registry is filled while the server is built, so the server is resolved first.
     */
    private function registry(string $server): RegistryInterface
    {
        static::assertInstanceOf(Server::class, static::getContainer()->get('mcp.server.' . $server));

        $registry = static::getContainer()->get('mcp.server.' . $server . '.registry');
        static::assertInstanceOf(RegistryInterface::class, $registry);

        return $registry;
    }
}
