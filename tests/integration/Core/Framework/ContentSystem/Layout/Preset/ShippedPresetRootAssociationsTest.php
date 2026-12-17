<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Preset;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\ContentSystemLayoutProvisioner;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\ContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Specification\ContentSystemLayoutPresetSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;

/**
 * The root associations the shipped presets declare: their values, that they resolve against the root source
 * the preset is provisioned for, and that provisioning stores them with the layout.
 *
 * @internal
 */
#[Package('framework')]
class ShippedPresetRootAssociationsTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const PRODUCT_DETAIL_PAGE_ASSOCIATIONS = ['manufacturer.media', 'properties.group', 'media.media'];

    /**
     * The root source each shipped preset is provisioned for.
     */
    private const PROVISIONED_FOR = [
        'Sw:ProductDetailPage' => ProductContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE,
        'Sw:CategoryPage' => CategoryContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE,
        'Sw:CategoryPageFullWidth' => CategoryContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE,
    ];

    #[TestDox('declares the product detail page associations and an empty list for every other shipped preset')]
    public function testShippedPresetsDeclareTheirAssociations(): void
    {
        $presets = static::getContainer()->get(ContentSystemLayoutPresetRegistry::class)->all();

        $declared = array_map(static fn (ContentSystemLayoutPresetSpecification $preset): array => $preset->rootAssociations, $presets);

        $expected = array_fill_keys(
            ['Sw:CategoryPage', 'Sw:CategoryPageFullWidth', 'Sw:BuyBox', 'Sw:ProductReviews', 'Sw:ImageSlider', 'Sw:MediaAndText', 'Sw:TabPanel'],
            [],
        );
        $expected['Sw:ProductDetailPage'] = self::PRODUCT_DETAIL_PAGE_ASSOCIATIONS;

        ksort($declared);
        ksort($expected);

        static::assertSame($expected, $declared);
    }

    #[TestDox('resolves every shipped preset list against the root source the preset is provisioned for')]
    public function testShippedPresetListsResolveAgainstTheirRootSource(): void
    {
        $presets = static::getContainer()->get(ContentSystemLayoutPresetRegistry::class)->all();
        $resolver = static::getContainer()->get(RootAssociationResolver::class);

        $checked = 0;
        foreach ($presets as $id => $preset) {
            if ($preset->rootAssociations === []) {
                continue;
            }

            static::assertArrayHasKey($id, self::PROVISIONED_FOR, \sprintf('The "%s" preset declares associations, so the root source it is provisioned for must be named here.', $id));
            static::assertSame([], $resolver->unresolvable(self::PROVISIONED_FOR[$id], $preset->rootAssociations), \sprintf('The "%s" preset declares a path that does not resolve against "%s".', $id, self::PROVISIONED_FOR[$id]));
            ++$checked;
        }

        static::assertGreaterThan(0, $checked);
    }

    #[TestDox('reports a path that does not walk to an association, so the resolution check can fail')]
    public function testTheResolutionCheckObservesAnUnresolvablePath(): void
    {
        $resolver = static::getContainer()->get(RootAssociationResolver::class);

        static::assertSame(
            ['manufacturer.name'],
            $resolver->unresolvable(ProductContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE, ['manufacturer.media', 'manufacturer.name']),
        );
    }

    #[TestDox('stores the preset list with the layout when provisioning from the product detail page preset')]
    public function testProvisioningStoresThePresetList(): void
    {
        $context = Context::createDefaultContext();

        $layoutId = static::getContainer()->get(ContentSystemLayoutProvisioner::class)->provisionFromPreset(
            'Provisioned product page',
            'Sw:ProductDetailPage',
            ProductContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE,
            $context,
        );

        /** @var EntityRepository<ContentLayoutCollection> $repository */
        $repository = static::getContainer()->get('content_layout.repository');
        $layout = $repository->search(new Criteria([$layoutId]), $context)->getEntities()->first();

        static::assertInstanceOf(ContentLayoutEntity::class, $layout);
        static::assertSame(self::PRODUCT_DETAIL_PAGE_ASSOCIATIONS, $layout->getRootAssociations());
    }
}
