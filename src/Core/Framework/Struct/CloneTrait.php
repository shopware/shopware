<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Struct;

use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
trait CloneTrait
{
    public function __clone()
    {
        /** @var array<string, object|array<mixed>> $variables */
        $variables = get_object_vars($this);
        foreach ($variables as $key => $value) {
            if (\is_object($value) && !$value instanceof \UnitEnum) {
                // @phpstan-ignore property.dynamicName (We have to allow dynamic properties here to copy all variables)
                $this->$key = CloneScope::copy($value);
            } elseif (\is_array($value)) {
                // @phpstan-ignore property.dynamicName (We have to allow dynamic properties here to copy all variables)
                $this->$key = CloneScope::copyArray($value);
            }
        }
    }
}
