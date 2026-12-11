<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Property\Aggregate\PropertyGroupOption;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(PropertyGroupOptionEntity::class)]
class PropertyGroupOptionEntityTest extends TestCase
{
    public function testCloneCopiesTheConfiguratorSetting(): void
    {
        $setting = new ProductConfiguratorSettingEntity();
        $setting->setPosition(1);

        $option = new PropertyGroupOptionEntity();
        $option->setConfiguratorSetting($setting);

        $copy = clone $option;
        $copy->getConfiguratorSetting()?->setPosition(99);

        static::assertNotSame($setting, $copy->getConfiguratorSetting());
        static::assertSame(1, $setting->getPosition());
    }

    public function testCloneKeepsAMissingConfiguratorSetting(): void
    {
        $copy = clone new PropertyGroupOptionEntity();

        static::assertNull($copy->getConfiguratorSetting());
    }
}
