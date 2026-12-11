<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SalesChannel\Detail;

use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Package('inventory')]
class ProductConfiguratorMemo implements ResetInterface
{
    /**
     * @var array<string, PropertyGroupCollection>
     */
    private array $loaded = [];

    public function get(string $key): ?PropertyGroupCollection
    {
        if (!isset($this->loaded[$key])) {
            return null;
        }

        return clone $this->loaded[$key];
    }

    public function set(string $key, PropertyGroupCollection $groups): void
    {
        $this->loaded = [$key => clone $groups];
    }

    public function reset(): void
    {
        $this->loaded = [];
    }
}
