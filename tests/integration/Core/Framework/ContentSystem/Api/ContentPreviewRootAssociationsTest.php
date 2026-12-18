<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Api\ContentPreviewPageBuilder;
use Shopware\Core\Framework\ContentSystem\Api\ContentPreviewPayloadStore;
use Shopware\Core\Framework\ContentSystem\Api\ContentPreviewRequest;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * A preview loads its page entity with the root associations the preview request carries, both when the
 * request is built directly and when it is read back through the token the preview URL holds. Those
 * associations are only shape-checked: a path that names no association of the entity is carried and loads
 * nothing.
 *
 * @internal
 */
#[Package('framework')]
class ContentPreviewRootAssociationsTest extends TestCase
{
    use IntegrationTestBehaviour;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        static::getContainer()->get('product.repository')->create([[
            'id' => $this->ids->create('product'),
            'name' => 'preview root associations product',
            'productNumber' => 'preview-root-associations',
            'stock' => 10,
            'active' => true,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false]],
            'tax' => ['name' => 'preview root associations tax', 'taxRate' => 19],
            'visibilities' => [[
                'salesChannelId' => TestDefaults::SALES_CHANNEL,
                'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
            ]],
            'manufacturer' => [
                'id' => $this->ids->create('manufacturer'),
                'name' => 'preview root associations manufacturer',
                'media' => ['id' => $this->ids->create('manufacturer-media'), 'fileName' => 'preview-root-associations-manufacturer'],
            ],
            'properties' => [[
                'id' => $this->ids->create('property-option'),
                'name' => 'Red',
                'group' => ['id' => $this->ids->create('property-group'), 'name' => 'Color'],
            ]],
        ]], Context::createDefaultContext());
    }

    #[TestDox('renders the preview with the root associations of its request and without the path that does not resolve')]
    public function testThePreviewRendersWithTheRequestedRootAssociations(): void
    {
        $product = $this->renderedProduct($this->previewRequest(['manufacturer.media', 'noSuchAssociation']));

        static::assertSame($this->ids->get('manufacturer-media'), $product->getManufacturer()?->getMedia()?->getId());
        static::assertNull($product->getProperties(), 'the properties are neither requested nor added by the product definition');
    }

    #[TestDox('renders the preview request read back from its stored token with the root associations the token kept')]
    public function testThePreviewRequestReadBackFromItsTokenRendersWithTheStoredRootAssociations(): void
    {
        $store = static::getContainer()->get(ContentPreviewPayloadStore::class);
        $loaded = $store->load($store->store($this->previewRequest(['properties.group'])));
        static::assertInstanceOf(ContentPreviewRequest::class, $loaded);

        $product = $this->renderedProduct($loaded);

        static::assertSame($this->ids->get('property-group'), $product->getProperties()?->first()?->getGroup()?->getId());
        static::assertNull($product->getManufacturer(), 'the manufacturer is neither requested nor added by the product definition');
    }

    private function renderedProduct(ContentPreviewRequest $request): SalesChannelProductEntity
    {
        $result = static::getContainer()->get(ContentPreviewPageBuilder::class)
            ->build($request, Context::createDefaultContext())['result'];

        $product = $result->tree[0]->properties['product'] ?? null;
        static::assertInstanceOf(SalesChannelProductEntity::class, $product);
        static::assertSame($this->ids->get('product'), $product->getId());

        return $product;
    }

    /**
     * One root that consumes the whole page product, so the rendered tree carries the product as it was loaded.
     *
     * @param list<string> $rootAssociations
     */
    private function previewRequest(array $rootAssociations): ContentPreviewRequest
    {
        return new ContentPreviewRequest(
            layout: [[
                'id' => $this->ids->create('grid'),
                'component' => 'Sw:Grid:Container',
                'acceptsContext' => [
                    'product' => ['type' => 'single', 'required' => false, 'scope' => 'root'],
                ],
            ]],
            rootAssociations: $rootAssociations,
            entityType: 'product',
            entityId: $this->ids->get('product'),
            salesChannelId: TestDefaults::SALES_CHANNEL,
        );
    }
}
