<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping\Inline;

use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\Log\Package;

/**
 * One `{{map:path}}` or `{{map:item@path}}` occurrence found in an author's text.
 *
 * `$match` preserves the author's spelling, including whitespace, for tokens inside markup, placeholder
 * substitution, and the parse response. Its byte length also locates the end of the span. Malformed tokens
 * are captured so diagnostics can report them and rendering can remove them. `$scope` says whether the path resolves
 * against the layout's root entity or the current item of the enclosing repeated slot; `$path` never carries the marker.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final readonly class InlineMappingToken
{
    /**
     * @param ConsumerScope::Root|ConsumerScope::Item $scope
     */
    public function __construct(
        public string $path,
        public string $match,
        public int $offset,
        public bool $insideMarkup = false,
        public bool $malformed = false,
        public ConsumerScope $scope = ConsumerScope::Root,
    ) {
    }
}
