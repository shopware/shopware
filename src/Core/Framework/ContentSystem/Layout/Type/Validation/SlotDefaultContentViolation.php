<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\Log\Package;

/**
 * One slot whose `defaultContent` the registered element types cannot resolve.
 *
 * @internal only for use by the content-system element types
 */
#[Package('framework')]
final readonly class SlotDefaultContentViolation
{
    public function __construct(
        public string $typeName,
        public string $typeSource,
        public string $slotName,
        public string $message,
    ) {
    }
}
