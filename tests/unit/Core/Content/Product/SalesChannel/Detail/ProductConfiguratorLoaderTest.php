<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SalesChannel\Detail;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingCollection;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingEntity;
use Shopware\Core\Content\Product\DataAbstractionLayer\VariantListingConfig;
use Shopware\Core\Content\Product\SalesChannel\Detail\AbstractAvailableCombinationLoader;
use Shopware\Core\Content\Product\SalesChannel\Detail\AvailableCombinationResult;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorLoader;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorMemo;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionCollection;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Content\Property\PropertyGroupDefinition;
use Shopware\Core\Content\Property\PropertyGroupEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductConfiguratorLoader::class)]
class ProductConfiguratorLoaderTest extends TestCase
{
    private const PARENT_ID = '019daa897f1b704f86f41462be8afdf5';
    private const RED_VARIANT_ID = '019daa897f1f731689ed4b566563a148';
    private const BLUE_VARIANT_ID = '019daa897f2072c5b5e1a0e3b4a1c0d2';
    private const OTHER_PARENT_ID = '01a1d4474a86707a92f9cc64b7728296';
    private const OTHER_PARENT_VARIANT_ID = '01a1d4474ade701ca18cffdd3d9ecb79';
    private const COLOR_GROUP_ID = '019c040bf56271d8b812ed5d5605c471';
    private const RED_ID = '019c040bf56271d8b812ed5d57f42178';
    private const BLUE_ID = '019c040bf56271d8b812ed5d58a1e3f9';
    private const RULE_ID = '019c040bf56271d8b812ed5d59b2f4a0';
    private const LANGUAGE_ID = '019c040bf56271d8b812ed5d5ac305b1';
    private const VERSION_ID = '019c040bf56271d8b812ed5d5bd416c2';
    private const OTHER_SALES_CHANNEL_ID = '019c040bf56271d8b812ed5d5ce527d3';
    private const CUSTOMER_ID = '019c040bf56271d8b812ed5d5df638e4';
    private const COUNTRY_ID = '019c040bf56271d8b812ed5d5e0749f5';
    private const COUNTRY_STATE_ID = '019c040bf56271d8b812ed5d5f185a06';
    private const ADDRESS_ID = '019c040bf56271d8b812ed5d60296b17';

    public function testLoadReadsTheConfiguratorOnceForTheSameProductAndContext(): void
    {
        $context = Generator::generateSalesChannelContext();
        $optionRepository = $this->buildColorOptionRepository(searches: 2);

        $combinationLoader = $this->createMock(AbstractAvailableCombinationLoader::class);
        $combinationLoader->expects($this->once())
            ->method('loadCombinations')
            ->willReturn($this->buildColorCombinations());

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $product = $this->buildRedVariant();
        $fromDetailRoute = $loader->load($product, $context);
        $fromBuyBox = $loader->load(clone $product, $context);

        static::assertCount(1, $optionRepository->searchedCriteria);
        static::assertEquals($fromDetailRoute, $fromBuyBox);
        static::assertNotSame($fromDetailRoute->get(self::COLOR_GROUP_ID), $fromBuyBox->get(self::COLOR_GROUP_ID));
    }

    public function testLoadReusesTheConfiguratorForAnotherContextInTheSameState(): void
    {
        $optionRepository = $this->buildColorOptionRepository(searches: 2);

        $combinationLoader = $this->createMock(AbstractAvailableCombinationLoader::class);
        $combinationLoader->expects($this->once())
            ->method('loadCombinations')
            ->willReturn($this->buildColorCombinations());

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $loader->load($this->buildRedVariant(), Generator::generateSalesChannelContext());
        $loader->load($this->buildRedVariant(), Generator::generateSalesChannelContext());

        static::assertCount(1, $optionRepository->searchedCriteria);
    }

    public function testLoadReadsAgainForAnotherSalesChannel(): void
    {
        $optionRepository = $this->buildColorOptionRepository(searches: 2);

        $combinationLoader = $this->createMock(AbstractAvailableCombinationLoader::class);
        $combinationLoader->expects($this->exactly(2))
            ->method('loadCombinations')
            ->willReturn($this->buildColorCombinations());

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $context = Generator::generateSalesChannelContext();
        $otherSalesChannel = clone $context->getSalesChannel();
        $otherSalesChannel->setId(self::OTHER_SALES_CHANNEL_ID);

        $loader->load($this->buildRedVariant(), $context);
        $loader->load($this->buildRedVariant(), Generator::generateSalesChannelContext(salesChannel: $otherSalesChannel));

        static::assertCount(2, $optionRepository->searchedCriteria);
    }

    /**
     * @param \Closure(SalesChannelProductEntity): void $changeProduct
     */
    #[DataProvider('productChangesThatAffectTheConfigurator')]
    public function testLoadReadsAgainWhenTheProductDiffers(\Closure $changeProduct): void
    {
        $context = Generator::generateSalesChannelContext();
        $optionRepository = $this->buildColorOptionRepository(searches: 2);

        $combinationLoader = $this->createMock(AbstractAvailableCombinationLoader::class);
        $combinationLoader->expects($this->exactly(2))
            ->method('loadCombinations')
            ->willReturn($this->buildColorCombinations());

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $loader->load($this->buildRedVariant(), $context);

        $otherProduct = $this->buildRedVariant();
        $changeProduct($otherProduct);
        $loader->load($otherProduct, $context);

        static::assertCount(2, $optionRepository->searchedCriteria);
    }

    public static function productChangesThatAffectTheConfigurator(): \Generator
    {
        yield 'another variant of the same parent selects other options' => [
            static function (SalesChannelProductEntity $product): void {
                $product->setId(self::BLUE_VARIANT_ID);
                $product->setOptionIds([self::BLUE_ID]);
            },
        ];

        yield 'a variant of another parent uses the same options' => [
            static function (SalesChannelProductEntity $product): void {
                $product->setId(self::OTHER_PARENT_VARIANT_ID);
                $product->setParentId(self::OTHER_PARENT_ID);
            },
        ];

        yield 'an individual group order sorts the groups differently' => [
            static function (SalesChannelProductEntity $product): void {
                $product->setVariantListingConfig(new VariantListingConfig(null, null, [
                    ['id' => self::COLOR_GROUP_ID, 'representation' => 'box', 'expressionForListings' => false],
                ]));
            },
        ];
    }

    /**
     * @param \Closure(SalesChannelContext): void $changeContext
     */
    #[DataProvider('contextChangesThatAffectTheConfigurator')]
    public function testLoadReadsAgainWhenTheSameContextChanged(\Closure $changeContext): void
    {
        $context = Generator::generateSalesChannelContext();
        $optionRepository = $this->buildColorOptionRepository(searches: 2);

        $combinationLoader = $this->createMock(AbstractAvailableCombinationLoader::class);
        $combinationLoader->expects($this->exactly(2))
            ->method('loadCombinations')
            ->willReturn($this->buildColorCombinations());

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $loader->load($this->buildRedVariant(), $context);
        $changeContext($context);
        $loader->load($this->buildRedVariant(), $context);

        static::assertCount(2, $optionRepository->searchedCriteria);
    }

    public static function contextChangesThatAffectTheConfigurator(): \Generator
    {
        yield 'the cart calculation changed the rules' => [
            static function (SalesChannelContext $context): void {
                $context->setRuleIds([self::RULE_ID]);
            },
        ];

        yield 'the context switched to another language' => [
            static function (SalesChannelContext $context): void {
                $context->getContext()->assign(['languageIdChain' => [self::LANGUAGE_ID, Defaults::LANGUAGE_SYSTEM]]);
            },
        ];

        yield 'the context switched to another version' => [
            static function (SalesChannelContext $context): void {
                $context->getContext()->assign(['versionId' => self::VERSION_ID]);
            },
        ];

        yield 'another customer logged in' => [
            static function (SalesChannelContext $context): void {
                $customer = new CustomerEntity();
                $customer->setId(self::CUSTOMER_ID);
                $context->assign(['customer' => $customer]);
            },
        ];

        yield 'the shipping location moved to another country' => [
            static function (SalesChannelContext $context): void {
                $context->assign(['shippingLocation' => self::buildShippingLocation(self::COUNTRY_ID, Generator::COUNTRY_STATE, Generator::CUSTOMER_ADDRESS)]);
            },
        ];

        yield 'the shipping location moved to another state' => [
            static function (SalesChannelContext $context): void {
                $context->assign(['shippingLocation' => self::buildShippingLocation(Generator::COUNTRY, self::COUNTRY_STATE_ID, Generator::CUSTOMER_ADDRESS)]);
            },
        ];

        yield 'the shipping location moved to another address' => [
            static function (SalesChannelContext $context): void {
                $context->assign(['shippingLocation' => self::buildShippingLocation(Generator::COUNTRY, Generator::COUNTRY_STATE, self::ADDRESS_ID)]);
            },
        ];
    }

    public function testLoadKeepsOnlyTheLatestConfigurator(): void
    {
        $context = Generator::generateSalesChannelContext();
        $optionRepository = $this->buildColorOptionRepository(searches: 3);

        $combinationLoader = $this->createMock(AbstractAvailableCombinationLoader::class);
        $combinationLoader->expects($this->exactly(3))
            ->method('loadCombinations')
            ->willReturn($this->buildColorCombinations());

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $blueVariant = $this->buildRedVariant();
        $blueVariant->setId(self::BLUE_VARIANT_ID);
        $blueVariant->setOptionIds([self::BLUE_ID]);

        $loader->load($this->buildRedVariant(), $context);
        $loader->load($blueVariant, $context);
        $loader->load($this->buildRedVariant(), $context);

        static::assertCount(3, $optionRepository->searchedCriteria);
    }

    public function testChangesToALoadedConfiguratorDoNotReachLaterLoads(): void
    {
        $context = Generator::generateSalesChannelContext();

        $combinationLoader = $this->createMock(AbstractAvailableCombinationLoader::class);
        $combinationLoader->expects($this->once())
            ->method('loadCombinations')
            ->willReturn($this->buildColorCombinations());

        $loader = new ProductConfiguratorLoader($combinationLoader, $this->buildColorOptionRepository(searches: 1), new ProductConfiguratorMemo());

        $first = $loader->load($this->buildRedVariant(), $context);
        $first->get(self::COLOR_GROUP_ID)?->getOptions()?->get(self::RED_ID)?->getConfiguratorSetting()?->setPosition(99);
        $first->get(self::COLOR_GROUP_ID)?->getOptions()?->remove(self::BLUE_ID);

        $second = $loader->load($this->buildRedVariant(), $context);
        $second->get(self::COLOR_GROUP_ID)?->getOptions()?->get(self::BLUE_ID)?->getConfiguratorSetting()?->setPosition(98);
        $second->remove(self::COLOR_GROUP_ID);

        $third = $loader->load($this->buildRedVariant(), $context);

        $options = $third->get(self::COLOR_GROUP_ID)?->getOptions();
        static::assertNotNull($options);
        static::assertSame([self::RED_ID, self::BLUE_ID], array_values($options->getIds()));
        static::assertSame(1, $options->get(self::RED_ID)?->getConfiguratorSetting()?->getPosition());
        static::assertSame(2, $options->get(self::BLUE_ID)?->getConfiguratorSetting()?->getPosition());
    }

    public function testResetForgetsLoadedConfigurators(): void
    {
        $context = Generator::generateSalesChannelContext();
        $optionRepository = $this->buildColorOptionRepository(searches: 2);

        $combinationLoader = $this->createMock(AbstractAvailableCombinationLoader::class);
        $combinationLoader->expects($this->exactly(2))
            ->method('loadCombinations')
            ->willReturn($this->buildColorCombinations());

        $memo = new ProductConfiguratorMemo();
        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, $memo);

        $loader->load($this->buildRedVariant(), $context);
        $memo->reset();
        $loader->load($this->buildRedVariant(), $context);

        static::assertCount(2, $optionRepository->searchedCriteria);
    }

    public function testLoadOrdersGroupsNotCoveredByTheIndividualConfigurationByPosition(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $groupAId = Uuid::randomHex();
        $groupBId = Uuid::randomHex();
        $groupCId = Uuid::randomHex();

        $optionAId = Uuid::randomHex();
        $optionBId = Uuid::randomHex();
        $optionCId = Uuid::randomHex();

        $context = Generator::generateSalesChannelContext();

        $combinationResult = new AvailableCombinationResult();
        $combinationResult->addCombination([$optionAId, $optionBId, $optionCId], true);

        $combinationLoader = static::createStub(AbstractAvailableCombinationLoader::class);
        $combinationLoader->method('loadCombinations')->willReturn($combinationResult);

        // the option order deliberately does not match the group positions
        $optionRepository = new StaticEntityRepository([
            new PropertyGroupOptionCollection([
                $this->buildOption($optionCId, 'c', $groupCId, 'c', 3, settingPosition: 1),
                $this->buildOption($optionAId, 'a', $groupAId, 'a', 1, settingPosition: 1),
                $this->buildOption($optionBId, 'b', $groupBId, 'b', 2, settingPosition: 1),
            ]),
        ]);

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $product = new SalesChannelProductEntity();
        $product->setId($variantId);
        $product->setParentId($parentId);
        $product->setOptionIds([$optionAId, $optionBId, $optionCId]);
        // only one group is sorted individually, the remaining ones must follow by group position
        $product->setVariantListingConfig(new VariantListingConfig(null, null, [
            [
                'id' => $groupBId,
                'representation' => 'box',
                'expressionForListings' => false,
            ],
        ]));

        $groups = $loader->load($product, $context);

        static::assertSame([$groupBId, $groupAId, $groupCId], array_values($groups->getIds()));
    }

    /**
     * When the current variant carries an option id without a
     * `product_configurator_setting` row (here: Blue), the sibling options must
     * stay combinable and the setting-less option must be surfaced from the
     * variant combinations.
     */
    public function testSizeOptionsRemainCombinableWhenCurrentVariantCarriesUnsetConfiguratorOption(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $colorGroupId = Uuid::randomHex();
        $sizeGroupId = Uuid::randomHex();

        $redOptionId = Uuid::randomHex();
        $blueOptionId = Uuid::randomHex(); // missing from product_configurator_setting
        $sizeSmallId = Uuid::randomHex();
        $sizeMediumId = Uuid::randomHex();

        $context = Generator::generateSalesChannelContext();

        $combinationResult = new AvailableCombinationResult();
        $combinationResult->addCombination([$redOptionId, $sizeSmallId], true);
        $combinationResult->addCombination([$redOptionId, $sizeMediumId], true);
        $combinationResult->addCombination([$blueOptionId, $sizeSmallId], true);
        $combinationResult->addCombination([$blueOptionId, $sizeMediumId], true);

        $combinationLoader = static::createStub(AbstractAvailableCombinationLoader::class);
        $combinationLoader->method('loadCombinations')->willReturn($combinationResult);

        $optionRepository = new StaticEntityRepository([
            new PropertyGroupOptionCollection([
                $this->buildOption($redOptionId, 'Red', $colorGroupId, 'Color', 1, settingPosition: 1),
                $this->buildOption($blueOptionId, 'Blue', $colorGroupId, 'Color', 1),
                $this->buildOption($sizeSmallId, 'S', $sizeGroupId, 'Size', 2, settingPosition: 1),
                $this->buildOption($sizeMediumId, 'M', $sizeGroupId, 'Size', 2, settingPosition: 2),
            ]),
        ]);

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $product = new SalesChannelProductEntity();
        $product->setId($variantId);
        $product->setParentId($parentId);
        $product->setOptionIds([$blueOptionId, $sizeSmallId]);

        $groups = $loader->load($product, $context);

        $sizeGroup = $groups->get($sizeGroupId);
        static::assertInstanceOf(PropertyGroupEntity::class, $sizeGroup);

        $sizeOptions = $sizeGroup->getOptions();
        static::assertNotNull($sizeOptions);

        $smallOption = $sizeOptions->get($sizeSmallId);
        static::assertInstanceOf(PropertyGroupOptionEntity::class, $smallOption);
        static::assertTrue(
            $smallOption->getCombinable(),
            'Small size must remain combinable when the current variant has an option id without configurator setting.'
        );

        $mediumOption = $sizeOptions->get($sizeMediumId);
        static::assertInstanceOf(PropertyGroupOptionEntity::class, $mediumOption);
        static::assertTrue(
            $mediumOption->getCombinable(),
            'Medium size must remain combinable when the current variant has an option id without configurator setting.'
        );

        $colorGroup = $groups->get($colorGroupId);
        static::assertInstanceOf(PropertyGroupEntity::class, $colorGroup);
        $colorOptions = $colorGroup->getOptions();
        static::assertNotNull($colorOptions);

        $redOption = $colorOptions->get($redOptionId);
        static::assertInstanceOf(PropertyGroupOptionEntity::class, $redOption);
        static::assertTrue(
            $redOption->getCombinable(),
            'The Red option must be selectable since Red variants exist in stock.'
        );

        $blueOptionResolved = $colorOptions->get($blueOptionId);
        static::assertInstanceOf(
            PropertyGroupOptionEntity::class,
            $blueOptionResolved,
            'The Blue option must be surfaced into the Color group even without a configurator setting.'
        );
        static::assertTrue(
            $blueOptionResolved->getCombinable(),
            'The surfaced Blue option must be selectable since Blue variants exist in stock.'
        );
    }

    public function testNoOptionLookupWhenProductHasNoCombinations(): void
    {
        $context = Generator::generateSalesChannelContext();

        $combinationLoader = static::createStub(AbstractAvailableCombinationLoader::class);
        $combinationLoader->method('loadCombinations')->willReturn(new AvailableCombinationResult());

        // Without combinations there is nothing to display, so the option
        // repository must not be queried at all. The empty static repository
        // throws on an unexpected search, doubling as the assertion.
        $optionRepository = new StaticEntityRepository([]);

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $product = new SalesChannelProductEntity();
        $product->setId(Uuid::randomHex());
        $product->setParentId(Uuid::randomHex());

        $groups = $loader->load($product, $context);

        static::assertCount(0, $groups);
    }

    public function testConfiguratorStaysHiddenWhenProductHasNoConfiguratorSettingsAtAll(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $colorGroupId = Uuid::randomHex();
        $sizeGroupId = Uuid::randomHex();

        $redOptionId = Uuid::randomHex();
        $sizeSmallId = Uuid::randomHex();

        $context = Generator::generateSalesChannelContext();

        $combinationResult = new AvailableCombinationResult();
        $combinationResult->addCombination([$redOptionId, $sizeSmallId], true);

        $combinationLoader = static::createStub(AbstractAvailableCombinationLoader::class);
        $combinationLoader->method('loadCombinations')->willReturn($combinationResult);

        // No option of the product carries a configurator setting: variants were
        // deliberately created without a configurator (supported API pattern), so
        // the product detail page must not render one.
        $optionRepository = new StaticEntityRepository([
            new PropertyGroupOptionCollection([
                $this->buildOption($redOptionId, 'Red', $colorGroupId, 'Color', 1),
                $this->buildOption($sizeSmallId, 'S', $sizeGroupId, 'Size', 2),
            ]),
        ]);

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $product = new SalesChannelProductEntity();
        $product->setId($variantId);
        $product->setParentId($parentId);
        $product->setOptionIds([$redOptionId, $sizeSmallId]);

        $groups = $loader->load($product, $context);

        static::assertCount(
            0,
            $groups,
            'A product without any configurator setting must not render a configurator.'
        );
    }

    public function testOptionWithoutGroupAssociationIsNotSurfaced(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $colorGroupId = Uuid::randomHex();
        $sizeGroupId = Uuid::randomHex();

        $redOptionId = Uuid::randomHex();
        $blueOptionId = Uuid::randomHex(); // missing from product_configurator_setting
        $sizeSmallId = Uuid::randomHex();

        $context = Generator::generateSalesChannelContext();

        $combinationResult = new AvailableCombinationResult();
        $combinationResult->addCombination([$redOptionId, $sizeSmallId], true);
        $combinationResult->addCombination([$blueOptionId, $sizeSmallId], true);

        $combinationLoader = static::createStub(AbstractAvailableCombinationLoader::class);
        $combinationLoader->method('loadCombinations')->willReturn($combinationResult);

        // The Blue option carries no group association and therefore cannot be
        // assigned to a configurator group.
        $blueOption = new PropertyGroupOptionEntity();
        $blueOption->setId($blueOptionId);
        $blueOption->setName('Blue');
        $blueOption->setTranslated(['name' => 'Blue']);

        $optionRepository = new StaticEntityRepository([
            new PropertyGroupOptionCollection([
                $this->buildOption($redOptionId, 'Red', $colorGroupId, 'Color', 1, settingPosition: 1),
                $this->buildOption($sizeSmallId, 'S', $sizeGroupId, 'Size', 2, settingPosition: 1),
                $blueOption,
            ]),
        ]);

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $product = new SalesChannelProductEntity();
        $product->setId($variantId);
        $product->setParentId($parentId);
        $product->setOptionIds([$blueOptionId, $sizeSmallId]);

        $groups = $loader->load($product, $context);

        $colorGroup = $groups->get($colorGroupId);
        static::assertInstanceOf(PropertyGroupEntity::class, $colorGroup);
        $colorOptions = $colorGroup->getOptions();
        static::assertNotNull($colorOptions);
        static::assertNull(
            $colorOptions->get($blueOptionId),
            'An option without group association must not be surfaced into the configurator.'
        );
    }

    public function testGroupWithoutAnySettingIsSurfacedFromVariantOptions(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $colorGroupId = Uuid::randomHex();
        $sizeGroupId = Uuid::randomHex();

        $redOptionId = Uuid::randomHex();
        $blueOptionId = Uuid::randomHex();
        $sizeSmallId = Uuid::randomHex();
        $sizeMediumId = Uuid::randomHex();

        $context = Generator::generateSalesChannelContext();

        $combinationResult = new AvailableCombinationResult();
        $combinationResult->addCombination([$redOptionId, $sizeSmallId], true);
        $combinationResult->addCombination([$redOptionId, $sizeMediumId], true);
        $combinationResult->addCombination([$blueOptionId, $sizeSmallId], true);
        $combinationResult->addCombination([$blueOptionId, $sizeMediumId], true);

        $combinationLoader = static::createStub(AbstractAvailableCombinationLoader::class);
        $combinationLoader->method('loadCombinations')->willReturn($combinationResult);

        // The Color group has no configurator settings at all - only the Size
        // group is configured.
        $optionRepository = new StaticEntityRepository([
            new PropertyGroupOptionCollection([
                $this->buildOption($redOptionId, 'Red', $colorGroupId, 'Color', 1),
                $this->buildOption($blueOptionId, 'Blue', $colorGroupId, 'Color', 1),
                $this->buildOption($sizeSmallId, 'S', $sizeGroupId, 'Size', 2, settingPosition: 1),
                $this->buildOption($sizeMediumId, 'M', $sizeGroupId, 'Size', 2, settingPosition: 2),
            ]),
        ]);

        $loader = new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo());

        $product = new SalesChannelProductEntity();
        $product->setId($variantId);
        $product->setParentId($parentId);
        $product->setOptionIds([$blueOptionId, $sizeSmallId]);

        $groups = $loader->load($product, $context);

        $colorGroup = $groups->get($colorGroupId);
        static::assertInstanceOf(
            PropertyGroupEntity::class,
            $colorGroup,
            'A group without any configurator setting must be surfaced when its options occur on variants.'
        );

        $colorOptions = $colorGroup->getOptions();
        static::assertNotNull($colorOptions);
        static::assertCount(2, $colorOptions);

        foreach ([$redOptionId, $blueOptionId] as $optionId) {
            $option = $colorOptions->get($optionId);
            static::assertInstanceOf(PropertyGroupOptionEntity::class, $option);
            static::assertTrue($option->getCombinable());
        }
    }

    public function testLoadFromCombinationsUsesTheGivenResultWithoutAskingTheLoader(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();
        $groupId = Uuid::randomHex();

        $redId = Uuid::randomHex();
        $blueId = Uuid::randomHex();

        $context = Generator::generateSalesChannelContext();

        $combinationLoader = static::createStub(AbstractAvailableCombinationLoader::class);
        $combinationLoader->method('loadCombinations')->willThrowException(
            new \LogicException('the supplied combinations have to be used')
        );

        $optionRepository = new StaticEntityRepository([
            new PropertyGroupOptionCollection([
                $this->buildOption($redId, 'red', $groupId, 'color', 1, settingPosition: 1),
            ]),
        ]);

        $product = new SalesChannelProductEntity();
        $product->setId($variantId);
        $product->setParentId($parentId);
        $product->setOptionIds([$redId]);

        // blue is left out of the result, so the caller has narrowed what may be offered
        $combinations = new AvailableCombinationResult();
        $combinations->addCombination([$redId], true);

        $groups = (new ProductConfiguratorLoader($combinationLoader, $optionRepository, new ProductConfiguratorMemo()))
            ->loadFromCombinations($product, $combinations, $context);

        static::assertSame([$groupId], array_values($groups->getIds()));

        $options = $groups->get($groupId)?->getOptions();
        static::assertNotNull($options);
        static::assertSame([$redId], array_values($options->getIds()));
        static::assertNotContains($blueId, $options->getIds());
    }

    public function testLoadFromCombinationsReturnsNoGroupsForAProductWithoutAParent(): void
    {
        $product = new SalesChannelProductEntity();
        $product->setId(Uuid::randomHex());

        $groups = (new ProductConfiguratorLoader(
            static::createStub(AbstractAvailableCombinationLoader::class),
            new StaticEntityRepository([]),
            new ProductConfiguratorMemo()
        ))->loadFromCombinations($product, new AvailableCombinationResult(), Generator::generateSalesChannelContext());

        static::assertCount(0, $groups);
    }

    private static function buildShippingLocation(string $countryId, string $countryStateId, string $addressId): ShippingLocation
    {
        $country = new CountryEntity();
        $country->setId($countryId);

        $countryState = new CountryStateEntity();
        $countryState->setId($countryStateId);

        $address = new CustomerAddressEntity();
        $address->setId($addressId);
        $address->setCountry($country);
        $address->setCountryState($countryState);

        return ShippingLocation::createFromAddress($address);
    }

    private function buildRedVariant(): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId(self::RED_VARIANT_ID);
        $product->setParentId(self::PARENT_ID);
        $product->setOptionIds([self::RED_ID]);

        return $product;
    }

    private function buildColorCombinations(): AvailableCombinationResult
    {
        $combinations = new AvailableCombinationResult();
        $combinations->addCombination([self::RED_ID], true);
        $combinations->addCombination([self::BLUE_ID], true);

        return $combinations;
    }

    /**
     * @return StaticEntityRepository<PropertyGroupOptionCollection>
     */
    private function buildColorOptionRepository(int $searches): StaticEntityRepository
    {
        return new StaticEntityRepository(array_map(
            fn () => new PropertyGroupOptionCollection([
                $this->buildOption(self::RED_ID, 'Red', self::COLOR_GROUP_ID, 'Color', groupPosition: 1, settingPosition: 1),
                $this->buildOption(self::BLUE_ID, 'Blue', self::COLOR_GROUP_ID, 'Color', groupPosition: 1, settingPosition: 2),
            ]),
            range(1, $searches)
        ));
    }

    private function buildOption(
        string $optionId,
        string $optionName,
        string $groupId,
        string $groupName,
        int $groupPosition,
        ?int $settingPosition = null
    ): PropertyGroupOptionEntity {
        $group = new PropertyGroupEntity();
        $group->setId($groupId);
        $group->setName($groupName);
        $group->setTranslated(['name' => $groupName]);
        $group->setPosition($groupPosition);
        $group->setSortingType(PropertyGroupDefinition::SORTING_TYPE_POSITION);

        $option = new PropertyGroupOptionEntity();
        $option->setId($optionId);
        $option->setName($optionName);
        $option->setTranslated(['name' => $optionName]);
        $option->setGroupId($groupId);
        $option->setGroup($group);

        if ($settingPosition !== null) {
            $setting = new ProductConfiguratorSettingEntity();
            $setting->setUniqueIdentifier(Uuid::randomHex());
            $setting->setId(Uuid::randomHex());
            $setting->setOptionId($optionId);
            $setting->setPosition($settingPosition);

            $option->setProductConfiguratorSettings(new ProductConfiguratorSettingCollection([$setting]));
        }

        return $option;
    }
}
