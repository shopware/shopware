<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductManufacturer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerCollection;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductManufacturerCollection::class)]
class ProductManufacturerCollectionTest extends TestCase
{
    /**
     * @param list<string|null> $names
     * @param list<int> $expectedOrder
     */
    #[DataProvider('manufacturerNames')]
    public function testSortsTranslatedNamesInPlaceAndPreservesEntitiesAndKeys(array $names, array $expectedOrder): void
    {
        $manufacturers = [];
        foreach ($names as $index => $name) {
            $manufacturer = new ProductManufacturerEntity();
            $manufacturer->setId(str_pad(dechex($index + 1), 32, '0', \STR_PAD_LEFT));
            $manufacturer->setName('Untranslated ' . $index);
            $manufacturer->setTranslated(['name' => $name]);
            $manufacturers[] = $manufacturer;
        }

        $collection = new ProductManufacturerCollection($manufacturers);
        $expected = [];
        foreach ($expectedOrder as $index) {
            $manufacturer = $manufacturers[$index];
            $expected[$manufacturer->getId()] = $manufacturer;
        }

        static::assertSame($collection, $collection->sortByName());
        static::assertSame($expected, $collection->getElements());
    }

    public function testMediaAccessorsAndAlias(): void
    {
        $first = new ProductManufacturerEntity();
        $first->setId('first');
        $first->setMediaId('media-a');
        $second = new ProductManufacturerEntity();
        $second->setId('second');
        $second->setMediaId('media-b');
        $collection = new ProductManufacturerCollection([$first, $second]);

        static::assertSame(['media-a', 'media-b'], array_values($collection->getMediaIds()));
        static::assertSame(['first' => $first], $collection->filterByMediaId('media-a')->getElements());
        static::assertSame('product_manufacturer_collection', $collection->getApiAlias());
    }

    /**
     * @return iterable<string, array{list<string|null>, list<int>}>
     */
    public static function manufacturerNames(): iterable
    {
        yield 'case insensitive translated names and stable ties' => [['Zoo', 'alpha', 'ALPHA', 'Beta'], [1, 2, 3, 0]];
        yield 'numeric names retain PHP comparison semantics' => [['10', '2', '1'], [2, 1, 0]];
        yield 'numbers inside names retain lexical ordering' => [['Shoes 2', 'Shoes 10'], [1, 0]];
        yield 'unicode names are lowercased before sorting' => [['Öl', 'Äther', 'äther'], [1, 2, 0]];
        yield 'null and empty names remain equal' => [['Zulu', null, '', 'Alpha'], [1, 2, 3, 0]];
        yield 'one manufacturer retains its key' => [['Only'], [0]];
        yield 'empty collection' => [[], []];
    }
}
