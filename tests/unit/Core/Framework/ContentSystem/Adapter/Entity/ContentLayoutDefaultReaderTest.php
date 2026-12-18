<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Adapter\Entity;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutDefaultReader;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutDefaultReader::class)]
class ContentLayoutDefaultReaderTest extends TestCase
{
    private const LAYOUT_ID = '0191c0a8b1f27d0e9a3c5e7f9b1d3f50';

    private const OTHER_LAYOUT_ID = '0191c0a8b1f27d0e9a3c5e7f9b1d3f51';

    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    private const OTHER_SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944e';

    #[TestDox('answers each layout that a default names once, in lower case')]
    public function testReadsTheDefaultLayouts(): void
    {
        $reader = $this->createReader([new ProductContentLayoutDefinition(), new CategoryContentLayoutDefinition()], [
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, null, '{"_value":"' . self::LAYOUT_ID . '"}'),
            $this->createRow(CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, self::SALES_CHANNEL_ID, '{"_value":"' . strtoupper(self::LAYOUT_ID) . '"}'),
            $this->createRow(CategoryContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, null, '{"_value":null}'),
        ]);

        static::assertSame([self::LAYOUT_ID], $reader->getDefaultLayoutIds());
    }

    #[TestDox('answers no default when no assignment definition declares a default config key')]
    public function testReadsNoDefaultWithoutADefaultConfigKey(): void
    {
        $reader = $this->createReader([new LandingPageContentLayoutDefinition()], [
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, null, '{"_value":"' . self::LAYOUT_ID . '"}'),
        ]);

        static::assertSame([], $reader->getDefaultLayoutIds());
        static::assertSame([], $reader->getDefaultsByEntityType());
        static::assertSame([], $reader->getSalesChannelDefaultLayoutIds('landing_page'));
    }

    #[DataProvider('configValueProvider')]
    #[TestDox('reads $_dataName')]
    public function testDecodesTheLayoutIdOfADefault(string $configValue, ?string $expected): void
    {
        $reader = $this->createReader([new ProductContentLayoutDefinition()], [
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, null, $configValue),
        ]);

        static::assertSame($expected === null ? [] : [$expected], $reader->getDefaultLayoutIds());
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function configValueProvider(): iterable
    {
        yield 'the id of the layout a default names' => ['{"_value":"' . self::LAYOUT_ID . '"}', self::LAYOUT_ID];
        yield 'an id in upper case as the same id in lower case' => ['{"_value":"' . strtoupper(self::LAYOUT_ID) . '"}', self::LAYOUT_ID];
        yield 'no layout from a value that is no id' => ['{"_value":"homepage"}', null];
        yield 'no layout from a value that is no text' => ['{"_value":12}', null];
        yield 'no layout from an empty default' => ['{"_value":null}', null];
        yield 'no layout from a value without the storage key' => ['"' . self::LAYOUT_ID . '"', null];
    }

    #[TestDox('answers the default for all sales channels and the own default of each sales channel, also one that names no layout, by entity type')]
    public function testReadsTheDefaultsByEntityType(): void
    {
        $reader = $this->createReader([new ProductContentLayoutDefinition(), new CategoryContentLayoutDefinition()], [
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, null, '{"_value":"' . self::LAYOUT_ID . '"}'),
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, self::SALES_CHANNEL_ID, '{"_value":"' . self::OTHER_LAYOUT_ID . '"}'),
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, self::OTHER_SALES_CHANNEL_ID, '{"_value":null}'),
        ]);

        static::assertSame([
            'product' => ['global' => self::LAYOUT_ID, 'salesChannels' => [self::SALES_CHANNEL_ID => self::OTHER_LAYOUT_ID, self::OTHER_SALES_CHANNEL_ID => null]],
            'category' => ['global' => null, 'salesChannels' => []],
        ], $reader->getDefaultsByEntityType());
    }

    #[TestDox('answers the layout of each sales channel whose own default names one, without the default for all sales channels')]
    public function testReadsTheOwnDefaultsOfTheSalesChannels(): void
    {
        $reader = $this->createReader([new ProductContentLayoutDefinition()], [
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, null, '{"_value":"' . self::LAYOUT_ID . '"}'),
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, self::SALES_CHANNEL_ID, '{"_value":"' . self::OTHER_LAYOUT_ID . '"}'),
            $this->createRow(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, self::OTHER_SALES_CHANNEL_ID, '{"_value":null}'),
        ]);

        static::assertSame([self::SALES_CHANNEL_ID => self::OTHER_LAYOUT_ID], $reader->getSalesChannelDefaultLayoutIds('product'));
    }

    /**
     * @param list<EntityDefinition> $definitions
     * @param list<array<string, string|null>> $rows the `system_config` rows the connection answers, whatever it is asked
     */
    private function createReader(array $definitions, array $rows): ContentLayoutDefaultReader
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($rows);

        return new ContentLayoutDefaultReader($this->createIndex($definitions), $connection);
    }

    /**
     * @return array<string, string|null>
     */
    private function createRow(string $configKey, ?string $salesChannelId, string $configValue): array
    {
        return ['configuration_key' => $configKey, 'sales_channel_id' => $salesChannelId, 'configuration_value' => $configValue];
    }

    /**
     * @param list<EntityDefinition> $definitions
     */
    private function createIndex(array $definitions): ContentLayoutAssignableIndex
    {
        $definitionRegistry = static::createStub(DefinitionInstanceRegistry::class);
        $definitionRegistry->method('getDefinitions')->willReturn($definitions);

        return new ContentLayoutAssignableIndex($definitionRegistry);
    }
}
