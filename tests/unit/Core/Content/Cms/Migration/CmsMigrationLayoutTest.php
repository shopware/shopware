<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\CmsMigrationLayout;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationLayout::class)]
class CmsMigrationLayoutTest extends TestCase
{
    public function testPlacesSeveralCellsInOneRowFromMdAndStacksThemOnMobile(): void
    {
        static::assertSame([
            'lg' => ['columns' => [['type' => 'auto'], ['type' => 'auto'], ['type' => 'auto']], 'areas' => [['a1', 'a2', 'a3']]],
            'sm' => ['columns' => [['type' => 'auto']], 'areas' => [['a1']]],
        ], CmsMigrationLayout::equalColumns(3));
    }

    public function testGivesASingleCellNoGrid(): void
    {
        static::assertNull(CmsMigrationLayout::equalColumns(1));
        static::assertNull(CmsMigrationLayout::equalColumns(0));
    }

    /**
     * @param array<string, mixed>|null $visibility
     * @param array<string, mixed> $expected
     */
    #[DataProvider('visibilities')]
    public function testShowsAnElementOnTheDevicesItsOldVisibilityAllows(?array $visibility, array $expected): void
    {
        static::assertSame($expected, CmsMigrationLayout::visibility($visibility));
    }

    public static function visibilities(): \Generator
    {
        yield 'no visibility' => [null, []];
        yield 'visible everywhere' => [['mobile' => true, 'tablet' => true, 'desktop' => true], []];
        yield 'hidden on mobile' => [['mobile' => false], ['display' => ['xs' => false, 'sm' => false, 'md' => true, 'lg' => true, 'xl' => true, 'xxl' => true]]];
        yield 'desktop only' => [
            ['mobile' => false, 'tablet' => false, 'desktop' => true],
            ['display' => ['xs' => false, 'sm' => false, 'md' => false, 'lg' => true, 'xl' => true, 'xxl' => true]],
        ];
    }
}
