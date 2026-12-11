<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\DataResolver;

use Shopware\Core\Framework\Log\Package;

/**
 * A path into the config of a CMS element. It starts with the config field and continues into its value.
 * Segments are separated by dots, `*` stands for every entry of a list, for example:
 *  - `media` reads the value of the `media` field
 *  - `sliderItems.*.mediaId` reads the `mediaId` of every item of the `sliderItems` field
 *  - `slider.*.item.media.*.id` reads the `id` of every media of the item of every slider entry
 *
 * @internal
 */
#[Package('discovery')]
final readonly class CmsConfigPath
{
    public const WILDCARD = '*';

    /**
     * The config field the path starts with.
     */
    public string $field;

    /**
     * @var list<string> the segments after the field
     */
    public array $segments;

    public function __construct(string $path)
    {
        $segments = explode('.', $path);
        $this->field = array_shift($segments);
        $this->segments = $segments;
    }

    public function hasWildcard(): bool
    {
        return \in_array(self::WILDCARD, $this->segments, true);
    }

    /**
     * Follows the segments into the value of the field.
     *
     * @return list<mixed> every value the path ends at; at most one without a wildcard
     */
    public function read(mixed $value): array
    {
        $values = [$value];
        foreach ($this->segments as $segment) {
            $next = [];
            foreach ($values as $current) {
                if (!\is_array($current)) {
                    continue;
                }

                if ($segment === self::WILDCARD) {
                    array_push($next, ...array_values($current));
                } elseif (\array_key_exists($segment, $current)) {
                    $next[] = $current[$segment];
                }
            }
            $values = $next;
        }

        return $values;
    }
}
