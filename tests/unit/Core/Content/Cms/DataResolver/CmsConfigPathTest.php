<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\DataResolver;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\DataResolver\CmsConfigPath;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsConfigPath::class)]
class CmsConfigPathTest extends TestCase
{
    public function testSplitsTheFieldFromTheSegments(): void
    {
        $path = new CmsConfigPath('sliderItems.*.mediaId');

        static::assertSame('sliderItems', $path->field);
        static::assertSame(['*', 'mediaId'], $path->segments);
        static::assertTrue($path->hasWildcard());
        static::assertFalse((new CmsConfigPath('media'))->hasWildcard());
    }

    /**
     * @param list<mixed> $expected
     */
    #[DataProvider('paths')]
    public function testReadsTheValuesThePathEndsAt(string $path, mixed $value, array $expected): void
    {
        static::assertSame($expected, (new CmsConfigPath($path))->read($value));
    }

    public static function paths(): \Generator
    {
        yield 'the field value itself' => ['media', 'media-id', ['media-id']];
        yield 'a key of the value' => ['product.id', ['id' => 'product-id'], ['product-id']];
        yield 'a missing key' => ['product.id', ['name' => 'Shirt'], []];
        yield 'every entry of a list' => [
            'sliderItems.*.mediaId',
            [['mediaId' => 'first'], ['url' => 'no-media'], ['mediaId' => 'second']],
            ['first', 'second'],
        ];
        yield 'nested lists' => [
            'slider.*.media.*.id',
            [['media' => [['id' => 'a'], ['id' => 'b']]], ['media' => [['id' => 'c']]]],
            ['a', 'b', 'c'],
        ];
        yield 'a segment into a scalar' => ['media.id', 'media-id', []];
    }
}
