<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\ApiDefinition;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * The values a field is documented to accept, merged from its `Choice` flag and the
 * `shopware.api.enum_provider` services that support it.
 */
#[Package('framework')]
final readonly class FieldAllowedValues
{
    /**
     * @param list<string|bool|int|float> $values
     * @param bool $strict true when the write layer rejects values outside of the list, false when the list is documentation only
     */
    public function __construct(
        public array $values,
        public bool $strict,
    ) {
    }
}
