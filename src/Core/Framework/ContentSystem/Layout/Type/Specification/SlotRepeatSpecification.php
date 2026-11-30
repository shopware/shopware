<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification;

use Shopware\Core\Framework\Log\Package;

/**
 * States that the component's template renders its slot once per item of a collection property. It describes the
 * loop the template performs and creates none.
 *
 * @phpstan-type SlotRepeatSchema = array{over: string, as: string}
 */
#[Package('framework')]
final readonly class SlotRepeatSpecification
{
    /**
     * @param string $over the top-level property of the owning type that holds the collection
     * @param string $as the name under which one item of the collection is offered inside the slot
     */
    public function __construct(
        private string $over,
        private string $as,
    ) {
    }

    public function over(): string
    {
        return $this->over;
    }

    public function as(): string
    {
        return $this->as;
    }

    /**
     * @return SlotRepeatSchema
     */
    public function toSchema(): array
    {
        return [
            'over' => $this->over,
            'as' => $this->as,
        ];
    }
}
