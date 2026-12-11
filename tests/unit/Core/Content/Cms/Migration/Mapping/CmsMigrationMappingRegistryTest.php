<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingLoader;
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
            new StaticCmsMigrationMappingLoader(['text' => ['layout' => []], 'image' => ['layout' => []]]),
            new StaticCmsMigrationMappingLoader(['text' => ['layout' => [['component' => 'AcmeApp:Text']]]]),
        ]);

        static::assertSame(['layout' => [['component' => 'AcmeApp:Text']]], $registry->get('text'));
        static::assertSame(['layout' => []], $registry->get('image'));
        static::assertNull($registry->get('video'));
    }

    public function testLoadsAgainAfterAReset(): void
    {
        $loader = new StaticCmsMigrationMappingLoader(['text' => ['layout' => []]]);
        $registry = new CmsMigrationMappingRegistry([$loader]);

        $registry->get('text');
        $registry->reset();
        $registry->get('text');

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
