<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Log\Package;

/**
 * The grid layouts and breakpoint styles the migration gives the containers it rebuilds the old page structure with.
 * The old CMS's mobile covers the xs and sm breakpoints, its tablet md and its desktop the rest.
 *
 * @internal
 */
#[Package('discovery')]
final class CmsMigrationLayout
{
    /**
     * The properties of a sidebar section: the old sidebar takes 4 of 12 columns from lg and 3 from xl, and stacks
     * above the content below lg.
     */
    public const SIDEBAR_SECTION_PROPERTIES = [
        'align' => 'start',
        'gridLayout' => [
            'lg' => ['columns' => [['type' => 'fraction', 'value' => 4], ['type' => 'fraction', 'value' => 8]], 'areas' => [['a1', 'a2']]],
            'xl' => ['columns' => [['type' => 'fraction', 'value' => 3], ['type' => 'fraction', 'value' => 9]], 'areas' => [['a1', 'a2']]],
            'sm' => self::STACKED,
            'md' => self::STACKED,
        ],
    ];

    /**
     * The properties of the sidebar and the content column of a sidebar section, which start at the top.
     */
    public const SIDEBAR_COLUMN_PROPERTIES = ['alignContent' => 'start'];

    /**
     * One column, so the cells stack.
     */
    private const STACKED = ['columns' => [['type' => 'auto']], 'areas' => [['a1']]];

    /**
     * A grid placing the given number of cells in one row from md, which falls back to lg, and stacking them on mobile
     * (xs and sm); null for a single cell, which needs no grid.
     *
     * @return array<string, mixed>|null
     */
    public static function equalColumns(int $count): ?array
    {
        if ($count < 2) {
            return null;
        }

        return [
            'lg' => [
                'columns' => array_fill(0, $count, ['type' => 'auto']),
                'areas' => [array_map(static fn (int $index): string => 'a' . $index, range(1, $count))],
            ],
            'sm' => self::STACKED,
        ];
    }

    /**
     * The style showing an element only on the devices the old visibility allows, empty when it shows on all.
     *
     * @param array<string, mixed>|null $visibility the old `mobile`, `tablet` and `desktop` flags, each true when missing
     *
     * @return array<string, mixed>
     */
    public static function visibility(?array $visibility): array
    {
        $mobile = (bool) ($visibility['mobile'] ?? true);
        $tablet = (bool) ($visibility['tablet'] ?? true);
        $desktop = (bool) ($visibility['desktop'] ?? true);

        if ($mobile && $tablet && $desktop) {
            return [];
        }

        return ['display' => ['xs' => $mobile, 'sm' => $mobile, 'md' => $tablet, 'lg' => $desktop, 'xl' => $desktop, 'xxl' => $desktop]];
    }
}
