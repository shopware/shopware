<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SalesChannel\Detail;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingEntity;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorMemo;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Content\Property\PropertyGroupEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductConfiguratorMemo::class)]
class ProductConfiguratorMemoTest extends TestCase
{
    private const COLOR_GROUP_ID = '019c040bf56271d8b812ed5d5605c471';
    private const SIZE_GROUP_ID = '019c040bf56271d8b812ed5d5605c472';
    private const RED_ID = '019c040bf56271d8b812ed5d57f42178';
    private const BLUE_ID = '019c040bf56271d8b812ed5d58a1e3f9';
    private const RED_SETTING_ID = '019c040bf56271d8b812ed5d59b2f4a0';

    public function testGetReturnsNothingForAnUnknownKey(): void
    {
        static::assertNull((new ProductConfiguratorMemo())->get('key'));
    }

    public function testGetReturnsACopyOfTheStoredConfigurator(): void
    {
        $memo = new ProductConfiguratorMemo();
        $groups = $this->buildGroups();
        $memo->set('key', $groups);

        $copy = $memo->get('key');

        static::assertEquals($groups, $copy);
        static::assertNotSame($groups, $copy);
        static::assertNotSame($this->getRedOption($groups)->getConfiguratorSetting(), $this->getRedOption($copy)->getConfiguratorSetting());
    }

    public function testChangesToTheStoredConfiguratorDoNotReachLaterCopies(): void
    {
        $memo = new ProductConfiguratorMemo();
        $groups = $this->buildGroups();
        $memo->set('key', $groups);

        $this->getRedOption($groups)->setName('Changed');
        $this->getRedOption($groups)->getConfiguratorSetting()?->setPosition(99);

        $copy = $memo->get('key');

        static::assertSame('Red', $this->getRedOption($copy)->getName());
        static::assertSame(1, $this->getRedOption($copy)->getConfiguratorSetting()?->getPosition());
    }

    public function testChangesToACopyDoNotReachLaterCopies(): void
    {
        $memo = new ProductConfiguratorMemo();
        $memo->set('key', $this->buildGroups());

        $first = $memo->get('key');
        $this->getRedOption($first)->getConfiguratorSetting()?->setPosition(99);
        $first?->remove(self::SIZE_GROUP_ID);

        $second = $memo->get('key');

        static::assertSame(1, $this->getRedOption($second)->getConfiguratorSetting()?->getPosition());
        static::assertSame([self::COLOR_GROUP_ID, self::SIZE_GROUP_ID], array_values($second?->getIds() ?? []));
    }

    public function testSetKeepsOnlyTheLatestConfigurator(): void
    {
        $memo = new ProductConfiguratorMemo();
        $memo->set('first', $this->buildGroups());
        $memo->set('second', $this->buildGroups());

        static::assertNull($memo->get('first'));
        static::assertNotNull($memo->get('second'));
    }

    public function testResetForgetsTheConfigurator(): void
    {
        $memo = new ProductConfiguratorMemo();
        $memo->set('key', $this->buildGroups());

        $memo->reset();

        static::assertNull($memo->get('key'));
    }

    private function buildGroups(): PropertyGroupCollection
    {
        $setting = new ProductConfiguratorSettingEntity();
        $setting->setId(self::RED_SETTING_ID);
        $setting->setOptionId(self::RED_ID);
        $setting->setPosition(1);

        $red = new PropertyGroupOptionEntity();
        $red->setId(self::RED_ID);
        $red->setName('Red');
        $red->setGroupId(self::COLOR_GROUP_ID);
        $red->setConfiguratorSetting($setting);

        $blue = new PropertyGroupOptionEntity();
        $blue->setId(self::BLUE_ID);
        $blue->setName('Blue');
        $blue->setGroupId(self::COLOR_GROUP_ID);

        $color = new PropertyGroupEntity();
        $color->setId(self::COLOR_GROUP_ID);
        $color->setOptions(new PropertyGroupOptionCollection([$red, $blue]));

        $size = new PropertyGroupEntity();
        $size->setId(self::SIZE_GROUP_ID);

        return new PropertyGroupCollection([$color, $size]);
    }

    private function getRedOption(?PropertyGroupCollection $groups): PropertyGroupOptionEntity
    {
        $option = $groups?->get(self::COLOR_GROUP_ID)?->getOptions()?->get(self::RED_ID);
        static::assertInstanceOf(PropertyGroupOptionEntity::class, $option);

        return $option;
    }
}
