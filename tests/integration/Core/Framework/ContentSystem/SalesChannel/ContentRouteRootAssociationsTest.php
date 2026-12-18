<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\SalesChannel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\ContentSystemLayoutProvisioner;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page entity of a Store API render is loaded with the associations its layout lists: a listed
 * association reaches the response although no element of the layout loads it itself, and an association
 * the layout does not list and the sales-channel product definition does not add stays out of the response.
 *
 * @internal
 */
#[Package('framework')]
#[Group('store-api')]
class ContentRouteRootAssociationsTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private IdsCollection $ids;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ids = new IdsCollection();
        $this->browser = $this->createSalesChannelBrowser();
        $this->createProduct();
    }

    #[TestDox('loads listed property groups onto the page product although no properties element is in the layout')]
    public function testListedPropertyGroupsLoadOnThePageProduct(): void
    {
        $this->saveProductConsumingLayout(['properties.group']);

        $product = $this->pageProduct();

        static::assertIsArray($product['properties']);
        static::assertSame([$this->ids->get('property-option')], array_column($product['properties'], 'id'));
        static::assertSame($this->ids->get('property-group'), $product['properties'][0]['group']['id'] ?? null);
        static::assertNull($product['manufacturer'], 'the manufacturer is neither listed nor added by the product definition');
        static::assertNull($product['tags'], 'the tags are neither listed nor added by the product definition');
    }

    #[TestDox('loads listed manufacturer media onto the page product although no manufacturer element is in the layout')]
    public function testListedManufacturerMediaLoadsOnThePageProduct(): void
    {
        $this->saveProductConsumingLayout(['manufacturer.media']);

        $product = $this->pageProduct();

        static::assertIsArray($product['manufacturer']);
        static::assertSame($this->ids->get('manufacturer'), $product['manufacturer']['id']);
        static::assertSame($this->ids->get('manufacturer-media'), $product['manufacturer']['media']['id'] ?? null);
        static::assertNull($product['properties'], 'the properties are neither listed nor added by the product definition');
    }

    #[TestDox('loads none of those associations for a layout that lists nothing')]
    public function testAnUnlistedAssociationStaysUnloaded(): void
    {
        $this->saveProductConsumingLayout([]);

        $product = $this->pageProduct();

        static::assertSame($this->ids->get('product'), $product['id']);
        static::assertNull($product['manufacturer']);
        static::assertNull($product['properties']);
        static::assertNull($product['tags']);
    }

    #[TestDox('renders manufacturer media, property groups and gallery media in a layout provisioned from the product detail page preset')]
    public function testAProvisionedProductDetailPageRendersItsRootAssociations(): void
    {
        static::getContainer()->get(ContentSystemLayoutProvisioner::class)->provisionFromPreset(
            'root associations product detail page',
            'Sw:ProductDetailPage',
            'product',
            Context::createDefaultContext(),
            entityId: $this->ids->get('product'),
        );

        $elements = $this->responseElements();

        $manufacturer = $this->propertiesOf($elements, 'Sw:Product:Manufacturer');
        static::assertSame($this->ids->get('manufacturer-media'), $manufacturer['product']['manufacturer']['media']['id'] ?? null);

        $properties = $this->propertiesOf($elements, 'Sw:Product:Properties');
        static::assertSame($this->ids->get('property-group'), $properties['product']['properties'][0]['group']['id'] ?? null);

        $gallery = $this->propertiesOf($elements, 'Sw:Media:Gallery');
        static::assertIsArray($gallery['mediaItems']);
        static::assertSame([$this->ids->get('gallery-media')], array_column($gallery['mediaItems'], 'id'));
    }

    private function createProduct(): void
    {
        $this->repository('product.repository')->create([[
            'id' => $this->ids->create('product'),
            'name' => 'root associations product',
            'productNumber' => 'root-associations',
            'stock' => 10,
            'active' => true,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false]],
            'tax' => ['name' => 'root associations tax', 'taxRate' => 19],
            'visibilities' => [[
                'salesChannelId' => $this->browser->getServerParameter('test-sales-channel-id'),
                'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
            ]],
            'manufacturer' => [
                'id' => $this->ids->create('manufacturer'),
                'name' => 'root associations manufacturer',
                'media' => ['id' => $this->ids->create('manufacturer-media'), 'fileName' => 'root-associations-manufacturer'],
            ],
            'properties' => [[
                'id' => $this->ids->create('property-option'),
                'name' => 'Red',
                'group' => ['id' => $this->ids->create('property-group'), 'name' => 'Color'],
            ]],
            'media' => [[
                'id' => $this->ids->create('product-media'),
                'position' => 0,
                'media' => ['id' => $this->ids->create('gallery-media'), 'fileName' => 'root-associations-gallery'],
            ]],
            'tags' => [['id' => $this->ids->create('tag'), 'name' => 'root associations tag']],
        ]], Context::createDefaultContext());
    }

    /**
     * One root that consumes the whole page product, so the response carries the product as it was loaded.
     *
     * @param list<string> $rootAssociations
     */
    private function saveProductConsumingLayout(array $rootAssociations): void
    {
        $this->repository('content_layout.repository')->create([[
            'id' => $this->ids->create('layout'),
            'name' => 'root associations',
            'version' => '1',
            'rootSource' => 'product',
            'rootAssociations' => $rootAssociations,
            'layout' => [[
                'id' => $this->ids->create('grid'),
                'component' => 'Sw:Grid:Container',
                'acceptsContext' => [
                    'product' => ['type' => 'single', 'required' => false, 'scope' => 'root'],
                ],
            ]],
        ]], Context::createDefaultContext());

        $this->repository('product_content_layout.repository')->create([[
            'id' => $this->ids->create('assignment'),
            'productId' => $this->ids->get('product'),
            'salesChannelId' => null,
            'contentLayoutId' => $this->ids->get('layout'),
        ]], Context::createDefaultContext());
    }

    /**
     * @return array<string, mixed>
     */
    private function pageProduct(): array
    {
        $product = $this->responseElements()[0]['properties']['product'] ?? null;
        static::assertIsArray($product);
        static::assertSame($this->ids->get('product'), $product['id']);

        return $product;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function responseElements(): array
    {
        $this->browser->request('GET', '/store-api/content/product/' . $this->ids->get('product'));
        $response = $this->browser->getResponse();
        $content = (string) $response->getContent();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $content);

        $body = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertIsList($body['elements']);

        return $body['elements'];
    }

    /**
     * The properties of the one element of `$component` in the rendered forest.
     *
     * @param list<array<string, mixed>> $elements
     *
     * @return array<string, mixed>
     */
    private function propertiesOf(array $elements, string $component): array
    {
        $found = [];
        $this->collectByComponent($elements, $component, $found);

        static::assertCount(1, $found, \sprintf('Expected exactly one rendered "%s" element.', $component));
        static::assertIsArray($found[0]['properties'] ?? null);

        return $found[0]['properties'];
    }

    /**
     * @param list<array<string, mixed>> $elements
     * @param list<array<string, mixed>> $found
     */
    private function collectByComponent(array $elements, string $component, array &$found): void
    {
        foreach ($elements as $element) {
            if (($element['component'] ?? null) === $component) {
                $found[] = $element;
            }

            foreach ($element['slots'] ?? [] as $children) {
                $this->collectByComponent($children, $component, $found);
            }
        }
    }

    /**
     * @return EntityRepository<EntityCollection<Entity>>
     */
    private function repository(string $serviceId): EntityRepository
    {
        $repository = static::getContainer()->get($serviceId);
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
