<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Codec;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Json;

/**
 * Both directions of the stored forest's wire shape: the list of root element arrays a layout column holds,
 * and the list of stored root elements it decodes to. A {@see StoredTree} is not built here: its root source and
 * root associations are not part of the forest's wire shape. The root associations column has its own pair of
 * methods, so a revision and the layout row store the list in the same bytes.
 *
 * It owns wire-level concerns only — the top level must be a list, and each entry must be an element shape.
 * Per-element work belongs to {@see StoredElementCodec}, including the nesting-depth guard, and every
 * tree-global invariant belongs to {@see StoredTree::duplicateElementIds()}: a forest that repeats an id decodes here
 * without complaint and is reported there.
 *
 * @internal
 */
#[Package('framework')]
final class StoredTreeCodec
{
    public function __construct(
        private readonly StoredElementCodec $elementCodec,
        private readonly RootAssociationPathRule $rootAssociationPathRule,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<StoredElement>
     */
    public function decode(array $data): array
    {
        if (!array_is_list($data)) {
            throw ContentSystemException::invalidFieldValueType('layout', 'list of elements', 'associative array');
        }

        $roots = [];
        foreach ($data as $index => $element) {
            if (!\is_array($element)) {
                throw ContentSystemException::invalidFieldValueType(
                    \sprintf('layout[%d]', $index),
                    'array',
                    get_debug_type($element)
                );
            }

            $roots[] = $this->elementCodec->decode($element);
        }

        return $roots;
    }

    /**
     * @param list<StoredElement> $roots
     *
     * @return list<array<string, mixed>>
     */
    public function encode(array $roots): array
    {
        return array_map(
            fn (StoredElement $root): array => $this->elementCodec->encode($root),
            $roots
        );
    }

    /**
     * The bytes a layout column and a revision store. Revisions and the column are compared by checksum, so
     * equal trees must encode to equal bytes: map members are ordered, since MariaDB keeps a JSON document's
     * member order as written while MySQL normalizes it.
     *
     * @param list<StoredElement> $roots
     */
    public function encodeToJson(array $roots): string
    {
        return Json::encode(self::ordered($this->encode($roots)));
    }

    /**
     * @return list<StoredElement>
     */
    public function decodeJson(string $json): array
    {
        // The associative decode turns an object with sequential numeric keys into a list.
        if (str_starts_with(ltrim($json), '{')) {
            throw ContentSystemException::invalidFieldValueType('layout', 'list of elements', 'object');
        }

        return $this->decode(Json::decodeToList($json));
    }

    /**
     * The bytes a `root_associations` column stores, on the layout row and on a revision alike.
     *
     * @param list<string> $rootAssociations
     */
    public function encodeRootAssociationsToJson(array $rootAssociations): string
    {
        return Json::encode($rootAssociations);
    }

    /**
     * A stored list that is not a list of association paths is a malformed row and throws.
     *
     * @return list<string>
     */
    public function decodeRootAssociationsJson(string $json): array
    {
        if (str_starts_with(ltrim($json), '{')) {
            throw ContentSystemException::invalidFieldValueType('rootAssociations', 'list of association paths', 'object');
        }

        $rootAssociations = Json::decodeToList($json, allowEmpty: false);

        if (!$this->rootAssociationPathRule->isValidList($rootAssociations)) {
            throw ContentSystemException::invalidFieldValueType('rootAssociations', 'list of association paths', get_debug_type($rootAssociations));
        }

        return $rootAssociations;
    }

    private static function ordered(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::ordered(...), $value);
        }

        ksort($value, \SORT_STRING);
        $value = array_map(self::ordered(...), $value);

        return array_is_list($value) ? (object) $value : $value;
    }
}
