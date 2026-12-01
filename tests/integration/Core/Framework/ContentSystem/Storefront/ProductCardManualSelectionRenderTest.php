<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Storefront;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\InsertElement;
use Shopware\Core\Framework\ContentSystem\Mutation\PersistedLayoutMutator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\ContentLayoutFixtureBehaviour;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins that a product card whose product an author selects manually loads that product with the groups of its
 * variant options: the variant summary of the card names each option with its group, which the listing provides
 * for its own cards but the entity loader loads only when the card's declared binding asks for it.
 *
 * The card is inserted through the persisted mutation path, so its data requirement comes from the type
 * declaration, and the selected product id is then saved like an editor save, through the DAL write.
 *
 * @internal
 */
#[Package('framework')]
class ProductCardManualSelectionRenderTest extends TestCase
{
    use ContentLayoutFixtureBehaviour;
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ids = new IdsCollection();
        $this->createTestCategory($this->ids->create('category'), 'Product card manual selection category');
        $this->createVariant();
        $this->persistLayout();
    }

    #[TestDox('renders the variant summary of a manually selected variant with the group of each option')]
    public function testManuallySelectedVariantRendersItsVariantSummary(): void
    {
        $cardId = $this->insertCard();
        $this->selectProduct($cardId, $this->ids->get('variant'));

        $response = $this->request('GET', 'content/category/' . $this->ids->get('category'), []);
        $html = (string) $response->getContent();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $html);

        $summaries = $this->query($html, '//*[@data-element-id="' . $cardId . '"]//*[contains(@class, "sw-product-variants__variant")]');
        static::assertCount(1, $summaries, $html);
        $summary = $summaries->item(0);
        static::assertInstanceOf(\DOMElement::class, $summary);
        static::assertStringContainsString('Color: Red', $summary->textContent);
    }

    private function insertCard(): string
    {
        $result = static::getContainer()->get(PersistedLayoutMutator::class)->mutate(
            $this->ids->get('layout'),
            static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($this->ids->get('layout')),
            new InsertElement(
                static::getContainer()->get(ContentSystemElementTypeRegistry::class),
                'Sw:Product:Card',
                static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class),
                static::getContainer()->get(BindingApplicator::class),
                parentElementId: $this->ids->get('grid'),
                slot: 'content',
            ),
            Context::createDefaultContext(),
        )->mutation;

        return $result->affectedElementIds[0];
    }

    private function selectProduct(string $cardId, string $productId): void
    {
        $tree = json_decode((string) json_encode($this->layout()->getLayout()), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($tree);
        static::assertSame($cardId, $tree[0]['slots']['content'][0]['id'] ?? null);
        static::assertSame(
            ['entity' => 'product', 'property' => 'productId', 'associations' => ['options.group']],
            $tree[0]['slots']['content'][0]['dataRequirements']['product']['config'] ?? null,
        );

        $tree[0]['slots']['content'][0]['properties']['productId'] = $productId;

        $this->repository('content_layout.repository')->update([[
            'id' => $this->ids->get('layout'),
            'layout' => $tree,
        ]], Context::createDefaultContext());
    }

    private function layout(): ContentLayoutEntity
    {
        $layout = $this->repository('content_layout.repository')
            ->search(new Criteria([$this->ids->get('layout')]), Context::createDefaultContext())
            ->getEntities()
            ->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    /**
     * @return \DOMNodeList<\DOMNameSpaceNode|\DOMNode>
     */
    private function query(string $html, string $expression): \DOMNodeList
    {
        $document = new \DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        static::assertTrue($loaded);

        $nodes = (new \DOMXPath($document))->query($expression);
        static::assertInstanceOf(\DOMNodeList::class, $nodes);

        return $nodes;
    }

    private function persistLayout(): void
    {
        $this->persistContentLayout($this->ids->create('layout'), 'product-card-manual-selection', '1.0.0', 'category', [[
            'id' => $this->ids->create('grid'),
            'component' => 'Sw:Grid:Container',
        ]]);

        $this->assignLayoutToCategory(
            $this->ids->create('assignment'),
            $this->ids->get('category'),
            $this->ids->get('layout'),
        );
    }

    private function createVariant(): void
    {
        $salesChannelIds = static::getContainer()->get(Connection::class)
            ->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM sales_channel');

        $this->repository('product.repository')->create([
            [
                'id' => $this->ids->create('parent'),
                'productNumber' => 'SW-CARD-PARENT',
                'name' => 'Product card manual selection',
                'active' => true,
                'stock' => 10,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false]],
                'tax' => ['id' => $this->ids->create('tax'), 'name' => 'product-card-manual-selection', 'taxRate' => 19],
                'visibilities' => array_map(
                    static fn (string $salesChannelId): array => [
                        'salesChannelId' => $salesChannelId,
                        'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
                    ],
                    $salesChannelIds,
                ),
            ],
            [
                'id' => $this->ids->create('variant'),
                'parentId' => $this->ids->get('parent'),
                'productNumber' => 'SW-CARD-VARIANT',
                'stock' => 10,
                'options' => [[
                    'id' => $this->ids->create('option'),
                    'name' => 'Red',
                    'group' => ['id' => $this->ids->create('group'), 'name' => 'Color'],
                ]],
            ],
        ], Context::createDefaultContext());
    }
}
