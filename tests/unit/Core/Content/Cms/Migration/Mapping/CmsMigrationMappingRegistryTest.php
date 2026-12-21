<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingLoader;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationElementMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationMappingRegistry::class)]
class CmsMigrationMappingRegistryTest extends TestCase
{
    public function testALaterLoaderReplacesAMappingOfTheSameType(): void
    {
        $registry = new CmsMigrationMappingRegistry([
            new StaticCmsMigrationMappingLoader(['text' => [], 'image' => []]),
            new StaticCmsMigrationMappingLoader(['text' => [new CmsMigrationElementMappingNode('AcmeApp:Text')]]),
        ]);

        static::assertEquals([new CmsMigrationElementMappingNode('AcmeApp:Text')], $registry->get('text'));
        static::assertSame([], $registry->get('image'));
        static::assertNull($registry->get('video'));
    }

    public function testKeepsTheElementTypeOfAMappingNamedLikeANumber(): void
    {
        $registry = new CmsMigrationMappingRegistry([
            new StaticCmsMigrationMappingLoader(['text' => []]),
            new StaticCmsMigrationMappingLoader(['123' => [new CmsMigrationElementMappingNode('Acme:Number')]]),
        ]);

        static::assertEquals([new CmsMigrationElementMappingNode('Acme:Number')], $registry->get('123'));
        static::assertSame([], $registry->get('text'));
    }

    public function testLoadsAgainAfterAReset(): void
    {
        $loader = new StaticCmsMigrationMappingLoader(['text' => []]);
        $registry = new CmsMigrationMappingRegistry([$loader]);

        $registry->get('text');
        $registry->reset();
        $registry->get('text');

        static::assertSame(2, $loader->loadCount);
    }
}

/**
 * @internal
 */
class StaticCmsMigrationMappingLoader extends AbstractCmsMigrationMappingLoader
{
    public int $loadCount = 0;

    /**
     * @param array<array-key, list<AbstractCmsMigrationMappingNode>> $mappings
     */
    public function __construct(private readonly array $mappings)
    {
    }

    public function load(): array
    {
        ++$this->loadCount;

        return $this->mappings;
    }
}
