<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;

/**
 * The shape of a slot's `defaultContent` that a type declaration can be checked for on its own. Whether a named
 * component is registered and admits the given properties needs every loaded type, so the element type registry
 * checks that.
 *
 * @internal only for use by the content-system element types
 */
#[Package('framework')]
#[\Attribute(\Attribute::TARGET_CLASS)]
final class SlotDefaultContent extends Constraint
{
    public string $listMessage = 'defaultContent must be a list of elements';

    public string $nodeMessage = 'A default content element must be a mapping';

    public string $componentMessage = 'A default content element must name its component as a non-blank string';

    public string $keysMessage = 'A default content element takes only component, properties and slots, got: {{ keys }}';

    public string $propertiesMessage = 'The properties of a default content element must be a map keyed by property name';

    public string $slotsMessage = 'The slots of a default content element must map slot names to lists of elements';

    public string $maxElementsMessage = 'defaultContent holds {{ count }} elements, more than the slot\'s maxElements of {{ limit }}';

    public string $allowListMessage = 'Component "{{ component }}" is not in the slot\'s allowList';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
