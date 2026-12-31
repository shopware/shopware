<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SearchKeyword;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SearchKeyword\AvailableKeywordLoader;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('inventory')]
class AvailableKeywordLoaderTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private IdsCollection $ids;

    private Context $context;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $productRepository;

    private AvailableKeywordLoader $loader;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->context = Context::createDefaultContext();
        $this->productRepository = static::getContainer()->get('product.repository');
        $this->loader = static::getContainer()->get(AvailableKeywordLoader::class);
    }

    public function testFetchReturnsOnlyKeywordsOfActiveProductsInTheSalesChannel(): void
    {
        $this->createSalesChannel([
            'id' => $this->ids->get('other-channel'),
            'domains' => [[
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                'url' => 'http://other-channel.test',
            ]],
        ]);
        $this->productRepository->create([
            (new ProductBuilder($this->ids, 'p1'))->name('Acetone')->price(10)->visibility()->build(),
            (new ProductBuilder($this->ids, 'p2'))->name('Acerola')->price(10)->visibility($this->ids->get('other-channel'))->build(),
            (new ProductBuilder($this->ids, 'p3'))->name('Acetate')->price(10)->visibility()->active(false)->build(),
        ], $this->context);

        static::assertSame(
            ['acetone'],
            $this->loader->fetch(['acetone', 'acerola', 'acetate'], TestDefaults::SALES_CHANNEL, $this->context)
        );
        static::assertSame(
            ['acerola'],
            $this->loader->fetch(['acetone', 'acerola', 'acetate'], $this->ids->get('other-channel'), $this->context)
        );
    }

    public function testFetchSkipsKeywordsOfDeletedProducts(): void
    {
        $this->productRepository->create([
            (new ProductBuilder($this->ids, 'p1'))->name('Acetone')->price(10)->visibility()->build(),
        ], $this->context);
        $this->productRepository->delete([['id' => $this->ids->get('p1')]], $this->context);

        static::assertSame([], $this->loader->fetch(['acetone'], TestDefaults::SALES_CHANNEL, $this->context));
    }

    public function testFetchReturnsKeywordsOfProductsHiddenFromSearch(): void
    {
        $this->productRepository->create([
            (new ProductBuilder($this->ids, 'p1'))
                ->name('Acetone')
                ->price(10)
                ->visibility(visibility: ProductVisibilityDefinition::VISIBILITY_LINK)
                ->build(),
        ], $this->context);

        static::assertSame(
            ['acetone'],
            $this->loader->fetch(['acetone'], TestDefaults::SALES_CHANNEL, $this->context),
            'Consumers with a lower required visibility use the same keywords'
        );
    }

    public function testFetchReturnsKeywordsOfVariantsInheritingVisibilityAndActiveState(): void
    {
        $variant = (new ProductBuilder($this->ids, 'p1.1'))->name('Acetylene')->price(10)->build();
        $variant['active'] = null;

        $this->productRepository->create([
            (new ProductBuilder($this->ids, 'p1'))->name('Acetone')->price(10)->visibility()->variant($variant)->build(),
        ], $this->context);

        static::assertSame(['acetylene'], $this->loader->fetch(['acetylene'], TestDefaults::SALES_CHANNEL, $this->context));
    }

    public function testFetchReturnsLiveAndDraftKeywordsInADraftVersion(): void
    {
        $variant = (new ProductBuilder($this->ids, 'p1.1'))->name('Acetylene')->price(10)->visibility()->build();
        $variant['active'] = null;

        $this->productRepository->create([
            (new ProductBuilder($this->ids, 'p1'))->name('Acetone')->price(10)->visibility()->variant($variant)->build(),
        ], $this->context);
        $draft = $this->context->createWithVersionId($this->productRepository->createVersion($this->ids->get('p1.1'), $this->context));
        $this->productRepository->update([['id' => $this->ids->get('p1.1'), 'name' => 'Acerola']], $draft);

        static::assertEqualsCanonicalizing(
            ['acetone', 'acerola'],
            $this->loader->fetch(['acetone', 'acerola'], TestDefaults::SALES_CHANNEL, $draft)
        );
        static::assertSame(
            ['acetone'],
            $this->loader->fetch(['acetone', 'acerola'], TestDefaults::SALES_CHANNEL, $this->context),
            'The live version does not know the draft name'
        );
    }
}
