<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Tool\ToolSearchTool;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;

/**
 * Ranks merchant queries against the descriptions of the registered core tools, so a reworded
 * description that drops a tool out of its queries fails here and not only in the evals.
 *
 * @internal
 */
#[Package('framework')]
class ToolSearchToolIntegrationTest extends TestCase
{
    use IntegrationTestBehaviour;

    #[DataProvider('queries')]
    public function testFindsTheToolOfAMerchantQueryInTheTopResults(string $query, string $expectedTool): void
    {
        // Building the admin server fills the registry the tool search reads.
        static::getContainer()->get('mcp.server.admin');
        $search = static::getContainer()->get(ToolSearchTool::class);

        $result = json_decode(json_encode($search($query), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($result);
        static::assertIsArray($result['data']);

        $names = array_map(static fn (array $entry): string => $entry['tool']['name'], $result['data']);

        static::assertContains($expectedTool, $names, \sprintf('"%s" ranks %s', $query, implode(', ', $names)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function queries(): iterable
    {
        yield 'shop name setting' => ['what is the shop name setting', 'shopware-system-config-read'];
        yield 'fields of an entity' => ['which fields does a product have', 'shopware-entity-schema'];
    }
}
