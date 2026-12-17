<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\RootAssociation;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;

/**
 * A list of root association paths in the shape {@see RootAssociationPathRule} states. `null` passes, so a
 * required list pairs it with `NotNull`.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class RootAssociationList extends Constraint
{
    public const INVALID_ERROR = '5c1f6b0e-7c4a-4d5e-9a8f-2b3c4d5e6f70';

    protected const ERROR_NAMES = [
        self::INVALID_ERROR => 'INVALID_ROOT_ASSOCIATION_LIST',
    ];

    public string $listMessage = 'The root associations must be a list of association paths.';

    public string $pathMessage = 'The root association {{ path }} must be one or more non-empty segments joined by ".".';
}
