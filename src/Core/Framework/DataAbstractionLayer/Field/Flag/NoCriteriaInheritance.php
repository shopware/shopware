<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Field\Flag;

use Shopware\Core\Framework\Log\Package;

/**
 * Reads of an inherited field still fall back to the parent, filters, sortings and aggregations use the own value only
 *
 * @internal
 */
#[Package('framework')]
class NoCriteriaInheritance extends Flag
{
    public function parse(): \Generator
    {
        yield 'no_criteria_inheritance' => true;
    }
}
