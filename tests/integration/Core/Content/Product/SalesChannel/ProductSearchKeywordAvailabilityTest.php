<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SalesChannel;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Search\ProductSearchRoute;
use Shopware\Core\Content\Product\SalesChannel\Suggest\ProductSuggestRoute;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('inventory')]
class ProductSearchKeywordAvailabilityTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private IdsCollection $ids;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        $this->createSalesChannel([
            'id' => $this->ids->get('plant-shop'),
            'domains' => [[
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                'url' => 'http://plant-shop.test',
            ]],
        ]);

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'propanone'))
                ->name('Propanone')
                ->price(10)
                ->visibility(TestDefaults::SALES_CHANNEL)
                ->add('customSearchKeywords', ['Aceton', 'Acetone'])
                ->build(),
            (new ProductBuilder($this->ids, 'ethanoic-anhydride'))
                ->name('Ethanoic anhydride')
                ->price(10)
                ->visibility(TestDefaults::SALES_CHANNEL)
                ->add('customSearchKeywords', ['Acetic anhydride'])
                ->build(),
        ], Context::createDefaultContext());

        $this->context = static::getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
    }

    public function testSearchFindsProductsWhenBetterMatchingKeywordsBelongToAnotherSalesChannel(): void
    {
        $this->createAcerProducts($this->ids->get('plant-shop'));

        $result = static::getContainer()->get(ProductSearchRoute::class)
            ->load(new Request(['search' => 'ace']), $this->context, new Criteria())
            ->getListingResult();

        static::assertEqualsCanonicalizing(['Propanone', 'Ethanoic anhydride'], $this->getNames($result->getEntities()));
    }

    public function testSuggestFindsProductsWhenBetterMatchingKeywordsBelongToAnotherSalesChannel(): void
    {
        $this->createAcerProducts($this->ids->get('plant-shop'));

        $result = static::getContainer()->get(ProductSuggestRoute::class)
            ->load(new Request(['search' => 'ace']), $this->context, new Criteria())
            ->getListingResult();

        static::assertEqualsCanonicalizing(['Propanone', 'Ethanoic anhydride'], $this->getNames($result->getEntities()));
    }

    public function testSearchFindsProductsWhenBetterMatchingKeywordsBelongToInactiveProducts(): void
    {
        $this->createAcerProducts(TestDefaults::SALES_CHANNEL, active: false);

        $result = static::getContainer()->get(ProductSearchRoute::class)
            ->load(new Request(['search' => 'ace']), $this->context, new Criteria())
            ->getListingResult();

        static::assertEqualsCanonicalizing(['Propanone', 'Ethanoic anhydride'], $this->getNames($result->getEntities()));
    }

    public function testAndSearchWithTypoFindsProductsWhenBetterMatchingKeywordsBelongToAnotherSalesChannel(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE product_search_config SET and_logic = 1');
        $this->createAcerProducts($this->ids->get('plant-shop'));

        $result = static::getContainer()->get(ProductSearchRoute::class)
            ->load(new Request(['search' => 'acetn']), $this->context, new Criteria())
            ->getListingResult();

        static::assertEqualsCanonicalizing(['Propanone', 'Ethanoic anhydride'], $this->getNames($result->getEntities()));
    }

    private function createAcerProducts(string $salesChannelId, bool $active = true): void
    {
        $names = [
            'Acer campestre',
            'Acer palmatum',
            'Acer platanoides',
            'Acer rubrum',
            'Acer saccharinum',
            'Acer negundo',
            'Acer griseum',
            'Acer japonicum',
        ];

        $products = [];
        foreach ($names as $name) {
            $products[] = (new ProductBuilder($this->ids, $name))
                ->name($name)
                ->price(10)
                ->active($active)
                ->visibility($salesChannelId)
                ->build();
        }

        static::getContainer()->get('product.repository')->create($products, Context::createDefaultContext());
    }

    /**
     * @return list<string>
     */
    private function getNames(ProductCollection $products): array
    {
        $names = [];
        foreach ($products as $product) {
            $names[] = $product->getTranslation('name');
        }

        return $names;
    }
}
