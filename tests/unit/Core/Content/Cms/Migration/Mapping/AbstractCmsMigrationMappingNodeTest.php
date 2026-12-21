<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationElementMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationPresetMappingNode;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(AbstractCmsMigrationMappingNode::class)]
class AbstractCmsMigrationMappingNodeTest extends TestCase
{
    /**
     * @return iterable<string, array{AbstractCmsMigrationMappingNode, bool}>
     */
    public static function nodeProvider(): iterable
    {
        yield 'a preset node' => [new CmsMigrationPresetMappingNode('Sw:BuyBox'), true];
        yield 'an element node' => [new CmsMigrationElementMappingNode('Sw:Content:Text'), false];
    }

    #[DataProvider('nodeProvider')]
    public function testTellsAPresetNodeFromAnElementNode(AbstractCmsMigrationMappingNode $node, bool $isPreset): void
    {
        static::assertSame($isPreset, $node->isPreset());
    }
}
