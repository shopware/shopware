<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Binding;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\LoaderBinding;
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
 * A shipped product element wired by its type's default binding specification loads what its component reads on
 * its own requirement, while the layout lists no root association. Each element carries the default's `product`
 * or `products` requirement exactly as the registry serves it, and the Store API content route serves the
 * element's resolved data.
 *
 * @internal
 */
#[Package('framework')]
#[Group('store-api')]
class ProductTypeDefaultAssociationsRenderTest extends TestCase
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
    }

    #[TestDox('serves the manufacturer media of a Sw:Product:Manufacturer element without a mapping while the layout lists nothing')]
    public function testManufacturerElementServesTheManufacturerMedia(): void
    {
        $this->createProduct();
        $this->persistLayout($this->defaultWiredElement('Sw:Product:Manufacturer', 'product', ['productId' => $this->ids->get('product')]));

        $product = $this->servedProperties()['product'] ?? null;
        static::assertIsArray($product);
        static::assertSame($this->ids->get('manufacturer-logo'), $product['manufacturer']['media']['id'] ?? null);
    }

    #[TestDox('serves the property group names of a Sw:Product:Properties element without a mapping while the layout lists nothing')]
    public function testPropertiesElementServesThePropertyGroupNames(): void
    {
        $this->createProduct();
        $this->persistLayout($this->defaultWiredElement('Sw:Product:Properties', 'product', ['productId' => $this->ids->get('product')]));

        $product = $this->servedProperties()['product'] ?? null;
        static::assertIsArray($product);
        static::assertIsArray($product['properties'] ?? null);

        $groupNames = array_map(
            static fn (array $option): mixed => $option['group']['translated']['name'] ?? null,
            array_values($product['properties']),
        );
        static::assertSame(['Colour'], $groupNames);
    }

    #[TestDox('serves the variant labels of the products of a Sw:Product:Slider element while the layout lists nothing')]
    public function testSliderElementServesTheVariantLabelsOfItsProducts(): void
    {
        $this->createProduct();
        $this->createVariant();
        $this->persistLayout($this->defaultWiredElement('Sw:Product:Slider', 'products', ['productIds' => [$this->ids->get('variant')]]));

        $products = $this->servedProperties()['products'] ?? null;
        static::assertIsArray($products);
        static::assertCount(1, $products);

        $variant = array_values($products)[0];
        static::assertIsArray($variant);
        static::assertIsArray($variant['options'] ?? null);

        $labels = array_map(
            static fn (array $option): string => ($option['group']['translated']['name'] ?? '') . ': ' . ($option['translated']['name'] ?? ''),
            array_values($variant['options']),
        );
        static::assertSame(['Size: Large'], $labels);
    }

    /**
     * An element of the given type whose reference is wired with the registry's config of the type's default
     * binding specification, so the requirement loads with whatever associations the type file declares.
     *
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private function defaultWiredElement(string $type, string $reference, array $properties): array
    {
        $registry = static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class);
        static::assertInstanceOf(AbstractContentSystemBindingSpecificationRegistry::class, $registry);

        $binding = $registry->get('core:' . $type)?->resolves()[$reference] ?? null;
        static::assertInstanceOf(LoaderBinding::class, $binding);

        return [
            'id' => $this->ids->create('element'),
            'component' => $type,
            'properties' => $properties,
            'dataRequirements' => [
                $reference => ['source' => $binding->loader, 'config' => $binding->config],
            ],
        ];
    }

    /**
     * The served `properties` map of the fixture's single content element.
     *
     * @return array<string, mixed>
     */
    private function servedProperties(): array
    {
        $this->browser->request('GET', '/store-api/content/product/' . $this->ids->get('product'));

        $response = $this->browser->getResponse();
        $content = (string) $response->getContent();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $content);

        $body = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);

        $properties = $body['elements'][0]['slots']['content'][0]['properties'] ?? null;
        static::assertIsArray($properties, 'The fixture element must be served with a properties map.');

        return $properties;
    }

    private function createProduct(): void
    {
        $this->repository('product.repository')->create([[
            'id' => $this->ids->create('product'),
            'name' => 'Trekking backpack',
            'productNumber' => 'type-default-associations-product',
            'stock' => 10,
            'active' => true,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false]],
            'tax' => ['id' => $this->ids->create('tax'), 'name' => 'type-default-tax', 'taxRate' => 19],
            'manufacturer' => [
                'id' => $this->ids->create('manufacturer'),
                'name' => 'Acme',
                'media' => [
                    'id' => $this->ids->create('manufacturer-logo'),
                    'fileName' => 'acme-logo',
                    'fileExtension' => 'png',
                    'mimeType' => 'image/png',
                    'path' => 'media/acme-logo.png',
                    'private' => false,
                ],
            ],
            'properties' => [[
                'id' => $this->ids->create('property-red'),
                'name' => 'Red',
                'group' => ['id' => $this->ids->create('group-colour'), 'name' => 'Colour'],
            ]],
            'visibilities' => [[
                'salesChannelId' => $this->browser->getServerParameter('test-sales-channel-id'),
                'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
            ]],
        ]], Context::createDefaultContext());
    }

    private function createVariant(): void
    {
        $this->repository('product.repository')->create([[
            'id' => $this->ids->create('variant'),
            'parentId' => $this->ids->get('product'),
            'productNumber' => 'type-default-associations-variant',
            'stock' => 10,
            'options' => [[
                'id' => $this->ids->create('option-large'),
                'name' => 'Large',
                'group' => ['id' => $this->ids->create('group-size'), 'name' => 'Size'],
            ]],
        ]], Context::createDefaultContext());
    }

    /**
     * One grid root holding the given element, assigned to the fixture product, with an empty root association
     * list.
     *
     * @param array<string, mixed> $element
     */
    private function persistLayout(array $element): void
    {
        $context = Context::createDefaultContext();

        $this->repository('content_layout.repository')->create([[
            'id' => $this->ids->create('layout'),
            'name' => 'product-type-default-associations',
            'version' => '1.0.0',
            'rootSource' => 'product',
            'rootAssociations' => [],
            'layout' => [[
                'id' => $this->ids->create('root-grid'),
                'component' => 'Sw:Grid:Container',
                'properties' => [],
                'slots' => ['content' => [$element]],
            ]],
        ]], $context);

        $this->repository('product_content_layout.repository')->create([[
            'id' => $this->ids->create('assignment'),
            'productId' => $this->ids->get('product'),
            'salesChannelId' => null,
            'contentLayoutId' => $this->ids->get('layout'),
        ]], $context);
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
