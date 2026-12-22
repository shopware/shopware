<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\Log\Package;

/**
 * The kinds of layout that the Layout overview lists, creates and manages. The value of a kind is the root source of
 * its layouts, which is the entity type of its assignment definition.
 *
 * The set of kinds is a decision of the core, not an extension point: each kind also needs its words, its icon and its
 * create flow in the Administration. Everything else that the Overview needs about a kind, such as its tables and its
 * default config key, comes from its assignment definition in {@see ContentLayoutAssignableIndex}. A test checks
 * that every assignment definition has a kind here, so a new one is not listed without a kind.
 *
 * A template is assigned to products or categories, which fall back to the default template of their kind. A page is
 * shown through its landing pages, which are created and deleted together with it, and it is no default.
 *
 * The order of the cases is the order that the sort by kind puts them in.
 *
 * @internal
 */
#[Package('framework')]
enum LayoutOverviewKind: string
{
    case Product = 'product';
    case Category = 'category';
    case Page = 'landing_page';

    public function isTemplate(): bool
    {
        return $this !== self::Page;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $kind): string => $kind->value, self::cases());
    }

    /**
     * @return list<string> the values of the kinds that are a template
     */
    public static function templateValues(): array
    {
        return array_values(array_map(
            static fn (self $kind): string => $kind->value,
            array_filter(self::cases(), static fn (self $kind): bool => $kind->isTemplate()),
        ));
    }
}
