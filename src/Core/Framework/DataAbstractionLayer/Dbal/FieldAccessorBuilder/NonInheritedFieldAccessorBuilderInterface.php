<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder;

use Shopware\Core\Framework\Log\Package;

/**
 * Marks accessor builders whose storage is written for parents and children separately,
 * so that criteria must not fall back to the parent, even if the field itself is inherited when it is read.
 *
 * @internal
 */
#[Package('framework')]
interface NonInheritedFieldAccessorBuilderInterface extends FieldAccessorBuilderInterface
{
}
