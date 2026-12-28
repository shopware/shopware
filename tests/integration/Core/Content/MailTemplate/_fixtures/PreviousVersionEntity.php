<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\MailTemplate\_fixtures;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

/**
 * An entity as a worker of the previous version exposes it to a template: without the properties added since
 *
 * @internal
 */
class PreviousVersionEntity
{
    private readonly PropertyAccessorInterface $accessor;

    /**
     * @param list<string> $missing
     * @param array<string, mixed> $replaced
     */
    public function __construct(
        private readonly Entity $entity,
        private readonly array $missing = [],
        private readonly array $replaced = [],
    ) {
        $this->accessor = PropertyAccess::createPropertyAccessor();
    }

    public function __isset(string $name): bool
    {
        return !\in_array($name, $this->missing, true) && $this->accessor->isReadable($this->entity, $name);
    }

    public function __get(string $name): mixed
    {
        return $this->replaced[$name] ?? $this->accessor->getValue($this->entity, $name);
    }
}
