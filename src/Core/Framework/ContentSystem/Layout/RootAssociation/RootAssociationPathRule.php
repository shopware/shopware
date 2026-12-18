<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\RootAssociation;

use Shopware\Core\Framework\Log\Package;

/**
 * The shape of a root association path and of a list of them, stated once for every surface that accepts one:
 * the layout field, the preset declaration, the request bodies and the `associations` config of an entity
 * loader. A path is one or more non-empty segments joined by `.`, in the form the DAL criteria accepts. The
 * shape says nothing about whether a path resolves; {@see RootAssociationResolver} decides that.
 *
 * @internal
 */
#[Package('framework')]
final readonly class RootAssociationPathRule
{
    /**
     * The value domain of one path as a JSON Schema `pattern`, the form the published schema carries.
     */
    public const SCHEMA_PATTERN = '^[^.]+(\.[^.]+)*$';

    /**
     * The `D` modifier keeps `$` from matching before a trailing newline.
     *
     * @phpstan-assert-if-true non-empty-string $path
     */
    public function isValidPath(string $path): bool
    {
        return preg_match('/' . self::SCHEMA_PATTERN . '/D', $path) === 1;
    }

    /**
     * Whether `$value` is a list whose every entry is a string of path shape.
     *
     * @phpstan-assert-if-true list<non-empty-string> $value
     */
    public function isValidList(mixed $value): bool
    {
        if (!\is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $path) {
            if (!\is_string($path) || !$this->isValidPath($path)) {
                return false;
            }
        }

        return true;
    }
}
