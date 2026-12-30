<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Scenario;

use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * A variant stores NULL for what it inherits from its parent. MCP reads resolve that like the
 * Storefront does, so the variant counts as active and shows the parent's name.
 *
 * @internal
 */
#[Package('framework')]
class ProductVariantInheritanceScenarioTest extends McpScenarioTestCase
{
    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ids = new IdsCollection();

        $parent = (new ProductBuilder($this->ids, 'parent'))
            ->name('Parent name')
            ->price(10.00)
            ->active(true)
            ->build();

        // No "active" and no name: the variant stores NULL and inherits both.
        $variant = [
            'id' => $this->ids->create('variant'),
            'parentId' => $this->ids->get('parent'),
            'productNumber' => 'variant',
            'stock' => 1,
        ];

        static::getContainer()->get('product.repository')->create([$parent, $variant], Context::createDefaultContext());
    }

    public function testSearchFiltersOnTheInheritedValue(): void
    {
        $output = $this->assertToolSucceeded(($this->entitySearchTool)('product', json_encode([
            'filter' => [
                ['type' => 'equalsAny', 'field' => 'id', 'value' => implode('|', [$this->ids->get('parent'), $this->ids->get('variant')])],
                ['type' => 'equals', 'field' => 'active', 'value' => true],
            ],
        ], \JSON_THROW_ON_ERROR)));

        static::assertSame(2, $output->meta['total']);
        static::assertEqualsCanonicalizing(
            [$this->ids->get('parent'), $this->ids->get('variant')],
            array_column($output->data, 'id'),
        );
    }

    public function testAggregateCountsTheVariant(): void
    {
        $output = $this->assertToolSucceeded(($this->entityAggregateTool)(
            'product',
            json_encode([['name' => 'count', 'type' => 'count', 'field' => 'id']], \JSON_THROW_ON_ERROR),
            json_encode([
                ['type' => 'equalsAny', 'field' => 'id', 'value' => implode('|', [$this->ids->get('parent'), $this->ids->get('variant')])],
                ['type' => 'equals', 'field' => 'active', 'value' => true],
            ], \JSON_THROW_ON_ERROR),
        ));

        static::assertSame(2, $output->data['aggregations']['count']['count']);
    }

    public function testReadReturnsTheInheritedValues(): void
    {
        $output = $this->assertToolSucceeded(($this->entityReadTool)('product', $this->ids->get('variant')));

        static::assertTrue($output->data['active']);
        static::assertSame('Parent name', $output->data['translated']['name']);
    }

    public function testSchemaMarksInheritableFields(): void
    {
        $output = $this->assertToolSucceeded(($this->entitySchemaTool)('product'));

        $fields = array_column($output->data['fields'], null, 'name');
        static::assertTrue($fields['active']['inheritable']);
        static::assertArrayNotHasKey('inheritable', $fields['id']);

        $associations = array_column($output->data['associations'], null, 'name');
        static::assertTrue($associations['manufacturer']['inheritable']);
    }
}
