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

        return $this->copy($this->loaded[$key]);
    }

    public function set(string $key, PropertyGroupCollection $groups): void
    {
        $this->loaded = [$key => $this->copy($groups)];
    }

    public function reset(): void
    {
        $this->loaded = [];
    }

    private function copy(PropertyGroupCollection $groups): PropertyGroupCollection
    {
        $copy = clone $groups;

        foreach ($copy as $group) {
            foreach ($group->getOptions() ?? [] as $option) {
                $setting = $option->getConfiguratorSetting();
                if ($setting !== null) {
                    $option->setConfiguratorSetting(clone $setting);
                }
            }
        }

        return $copy;
    }
}
