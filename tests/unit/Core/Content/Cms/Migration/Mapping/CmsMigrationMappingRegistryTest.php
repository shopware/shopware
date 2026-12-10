<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingLoader;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingKind;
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
            new StaticCmsMigrationMappingLoader(['elements' => ['text' => ['layout' => []], 'image' => ['layout' => []]]]),
            new StaticCmsMigrationMappingLoader(['elements' => ['text' => ['layout' => [['component' => 'AcmeApp:Text']]]]]),
        ]);

        static::assertSame(['layout' => [['component' => 'AcmeApp:Text']]], $registry->get(CmsMigrationMappingKind::Element, 'text'));
        static::assertSame(['layout' => []], $registry->get(CmsMigrationMappingKind::Element, 'image'));
        static::assertNull($registry->get(CmsMigrationMappingKind::Block, 'text'));
    }

    public function testLoadsAgainAfterAReset(): void
    {
        $loader = new StaticCmsMigrationMappingLoader(['elements' => ['text' => ['layout' => []]]]);
        $registry = new CmsMigrationMappingRegistry([$loader]);

        $registry->get(CmsMigrationMappingKind::Element, 'text');
        $registry->reset();
        $registry->get(CmsMigrationMappingKind::Element, 'text');

        static::assertSame(2, $loader->loadCount);
    }
}

/**
 * @internal
 *
 * @phpstan-import-type Mappings from AbstractCmsMigrationMappingLoader
 */
class StaticCmsMigrationMappingLoader extends AbstractCmsMigrationMappingLoader
{
    public int $loadCount = 0;

    /**
     * @param Mappings $mappings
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
