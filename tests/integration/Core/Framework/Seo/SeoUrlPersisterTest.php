<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Seo;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlCollection;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlEntity;
use Shopware\Core\Content\Seo\SeoUrlGenerator;
use Shopware\Core\Content\Seo\SeoUrlPersister;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteInterface;
use Shopware\Core\Content\Seo\Validation\Constraint\ValidSeoPathInfo;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Content\Test\TestNavigationSeoUrlRoute;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\Seo\StorefrontSalesChannelTestHelper;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Storefront\Framework\Seo\SeoUrlRoute\ProductPageSeoUrlRoute;

/**
 * @internal
 */
#[Package('inventory')]
class SeoUrlPersisterTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;
    use StorefrontSalesChannelTestHelper;

    private const ANOTHER_ROUTE_NAME = 'another.route';

    private const LANGUAGE_IDS = [
        'en' => '1a2b3c4d5e6f708090a1b2c3d4e5f607',
        'de' => '2b3c4d5e6f708090a1b2c3d4e5f60708',
    ];

    private IdsCollection $ids;

    /**
     * @var EntityRepository<SeoUrlCollection>
     */
    private EntityRepository $seoUrlRepository;

    private SeoUrlPersister $seoUrlPersister;

    /**
     * @var EntityRepository<CategoryCollection>
     */
    private EntityRepository $categoryRepository;

    private SeoUrlGenerator $seoUrlGenerator;

    private SalesChannelEntity $salesChannel;

    /**
     * @var EntityRepository<SalesChannelCollection>
     */
    private EntityRepository $salesChannelRepository;

    protected function setUp(): void
    {
        $this->seoUrlRepository = static::getContainer()->get('seo_url.repository');
        $this->seoUrlPersister = static::getContainer()->get(SeoUrlPersister::class);
        $this->categoryRepository = static::getContainer()->get('category.repository');
        $this->seoUrlGenerator = static::getContainer()->get(SeoUrlGenerator::class);
        $this->salesChannelRepository = static::getContainer()->get('sales_channel.repository');

        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('DELETE FROM `sales_channel`');
        $connection->executeStatement('DELETE FROM `seo_url`');

        $id = $this->createSalesChannel()['id'];
        $salesChannels = $this->salesChannelRepository
            ->search(new Criteria([$id]), Context::createDefaultContext())
            ->getEntities();

        static::assertInstanceOf(SalesChannelEntity::class, $salesChannels->first());
        $this->salesChannel = $salesChannels->first();
    }

    public function testUpdateSeoUrlsDefault(): void
    {
        $context = Context::createDefaultContext();

        $fk = Uuid::randomHex();
        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
        ];
        $this->seoUrlPersister->updateSeoUrls($context, 'foo.route', array_column($seoUrlUpdates, 'foreignKey'), $seoUrlUpdates, $this->salesChannel);
        $seoUrls = $this->seoUrlRepository->search(new Criteria(), Context::createDefaultContext())->getEntities();
        static::assertCount(1, $seoUrls);

        $this->seoUrlPersister->updateSeoUrls($context, 'foo.route', array_column($seoUrlUpdates, 'foreignKey'), $seoUrlUpdates, $this->salesChannel);
        $seoUrls = $this->seoUrlRepository->search(new Criteria(), Context::createDefaultContext())->getEntities();
        static::assertCount(1, $seoUrls);

        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path-2',
            ],
        ];
        $this->seoUrlPersister->updateSeoUrls($context, 'foo.route', array_column($seoUrlUpdates, 'foreignKey'), $seoUrlUpdates, $this->salesChannel);
        $seoUrls = $this->seoUrlRepository->search(new Criteria(), Context::createDefaultContext())->getEntities();

        static::assertCount(2, $seoUrls);

        $canonicalUrls = $seoUrls->filterByProperty('isCanonical', true);
        static::assertCount(1, $canonicalUrls);

        $first = $canonicalUrls->first();
        static::assertInstanceOf(SeoUrlEntity::class, $first);
        static::assertSame('fancy-path-2', $first->getSeoPathInfo());

        $obsoletedSeoUrls = $seoUrls->filterByProperty('isCanonical', null);

        static::assertCount(1, $obsoletedSeoUrls);

        $first = $obsoletedSeoUrls->first();
        static::assertInstanceOf(SeoUrlEntity::class, $first);
        static::assertSame('fancy-path', $first->getSeoPathInfo());
    }

    public function testGeneratedSeoUrlsWithDisallowedCharactersAreSanitised(): void
    {
        $context = Context::createDefaultContext();

        $fk = Uuid::randomHex();
        // Valid percent-escapes (`rawurlencode(slugify(...))` output for
        // non-ASCII slug configs) and query strings are URL-allowed and must
        // survive; only sequences that break the storefront router are
        // filtered (here the `#` and the stray `%`, see #13796).
        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'caf%C3%A9/with#frag%/url?q=1',
            ],
        ];

        $this->seoUrlPersister->updateSeoUrls($context, 'foo.route', array_column($seoUrlUpdates, 'foreignKey'), $seoUrlUpdates, $this->salesChannel);

        $seoUrls = $this->seoUrlRepository->search(new Criteria(), Context::createDefaultContext())->getEntities();
        static::assertCount(1, $seoUrls);

        $first = $seoUrls->first();
        static::assertInstanceOf(SeoUrlEntity::class, $first);

        $stored = $first->getSeoPathInfo();
        static::assertDoesNotMatchRegularExpression(
            ValidSeoPathInfo::DISALLOWED_CHARACTERS_PATTERN,
            $stored,
            'Persisted SEO path must not contain router-breaking characters'
        );
        static::assertSame('caf%C3%A9/with-frag-/url?q=1', $stored);
    }

    public function testDuplicatesSameSalesChannel(): void
    {
        $salesChannelId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelId, 'test');

        $fk1 = Uuid::randomHex();
        $fk2 = Uuid::randomHex();
        $seoUrlUpdates = [
            [
                'salesChannelId' => $salesChannelId,
                'foreignKey' => $fk1,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
            [
                'salesChannelId' => $salesChannelId,
                'foreignKey' => $fk2,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
        ];
        $fks = array_column($seoUrlUpdates, 'foreignKey');
        $this->seoUrlPersister->updateSeoUrls(Context::createDefaultContext(), 'r', $fks, $seoUrlUpdates, $this->salesChannel);

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('foreignKey', [$fk1, $fk2]));

        $result = $this->seoUrlRepository->search($criteria, Context::createDefaultContext())->getEntities();

        static::assertCount(1, $result);
        $first = $result->first();
        static::assertInstanceOf(SeoUrlEntity::class, $first);
        static::assertSame($fk2, $first->getForeignKey());
    }

    public function testReturnToPreviousUrl(): void
    {
        $salesChannelId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelId, 'test');

        $fk1 = Uuid::randomHex();
        $initialSeoUrlUpdates = [
            [
                'salesChannelId' => $salesChannelId,
                'foreignKey' => $fk1,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
        ];
        $fks = array_column($initialSeoUrlUpdates, 'foreignKey');
        $this->seoUrlPersister->updateSeoUrls(Context::createDefaultContext(), 'r', $fks, $initialSeoUrlUpdates, $this->salesChannel);

        $intermediateSeoUrlUpdates = [
            [
                'salesChannelId' => $salesChannelId,
                'foreignKey' => $fk1,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'intermediate',
            ],
        ];
        $this->seoUrlPersister->updateSeoUrls(Context::createDefaultContext(), 'r', $fks, $intermediateSeoUrlUpdates, $this->salesChannel);
        $this->seoUrlPersister->updateSeoUrls(Context::createDefaultContext(), 'r', $fks, $initialSeoUrlUpdates, $this->salesChannel);

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('foreignKey', [$fk1]));

        $result = $this->seoUrlRepository->search($criteria, Context::createDefaultContext())->getEntities();
        static::assertCount(2, $result);

        $canonicals = $result->filterByProperty('isCanonical', true);
        static::assertCount(1, $canonicals);

        $canonical = $canonicals->first();
        static::assertInstanceOf(SeoUrlEntity::class, $canonical);
        static::assertSame($fk1, $canonical->getForeignKey());
    }

    public function testSameSeoPathDifferentLanguage(): void
    {
        $defaultContext = Context::createDefaultContext();
        $deContext = new Context($defaultContext->getSource(), [], $defaultContext->getCurrencyId(), [$this->getDeDeLanguageId()]);

        $fk = Uuid::randomHex();
        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
        ];
        $fks = array_column($seoUrlUpdates, 'foreignKey');
        $this->seoUrlPersister->updateSeoUrls($defaultContext, 'r', $fks, $seoUrlUpdates, $this->salesChannel);

        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
        ];
        $fks = array_column($seoUrlUpdates, 'foreignKey');
        $this->seoUrlPersister->updateSeoUrls($deContext, 'r', $fks, $seoUrlUpdates, $this->salesChannel);

        $criteria = (new Criteria())->addFilter(new EqualsFilter('routeName', 'r'));

        $result = $this->seoUrlRepository->search($criteria, $defaultContext)->getEntities();
        static::assertCount(2, $result);
    }

    public function testSameSeoPathInfoDifferentSalesChannels(): void
    {
        $context = Context::createDefaultContext();

        $salesChannelAId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelAId, 'test a');

        $salesChannelBId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelBId, 'test b');

        $fk = Uuid::randomHex();
        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
        ];
        $fks = array_column($seoUrlUpdates, 'foreignKey');
        $this->seoUrlPersister->updateSeoUrls($context, 'r', $fks, $seoUrlUpdates, $this->salesChannel);

        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'salesChannelId' => $salesChannelAId,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
        ];
        $fks = array_column($seoUrlUpdates, 'foreignKey');
        $this->seoUrlPersister->updateSeoUrls($context, 'r', $fks, $seoUrlUpdates, $this->salesChannel);

        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'salesChannelId' => $salesChannelBId,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-path',
            ],
        ];
        $fks = array_column($seoUrlUpdates, 'foreignKey');
        $this->seoUrlPersister->updateSeoUrls($context, 'r', $fks, $seoUrlUpdates, $this->salesChannel);

        $criteria = (new Criteria())->addFilter(new EqualsFilter('routeName', 'r'));
        /** @var SeoUrlCollection $result */
        $result = $this->seoUrlRepository->search($criteria, $context)->getEntities();
        static::assertCount(3, $result);
    }

    public function testUpdateDefaultIsModified(): void
    {
        $context = Context::createDefaultContext();

        $fk = Uuid::randomHex();
        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'default',
                'isModified' => false,
            ],
        ];
        $this->seoUrlPersister->updateSeoUrls($context, 'foo.route', array_column($seoUrlUpdates, 'foreignKey'), $seoUrlUpdates, $this->salesChannel);
        $seoUrls = $this->seoUrlRepository->search(new Criteria(), Context::createDefaultContext())->getEntities();
        static::assertCount(1, $seoUrls);

        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'fancy-override',
                'isModified' => true,
            ],
        ];
        $this->seoUrlPersister->updateSeoUrls($context, 'foo.route', array_column($seoUrlUpdates, 'foreignKey'), $seoUrlUpdates, $this->salesChannel);
        $seoUrls = $this->seoUrlRepository->search(new Criteria(), Context::createDefaultContext())->getEntities();

        static::assertCount(2, $seoUrls);
        $canon = $seoUrls->filterByProperty('isCanonical', true)->first();
        static::assertNotNull($canon);

        static::assertTrue($canon->getIsModified());
        static::assertSame('fancy-override', $canon->getSeoPathInfo());

        $seoUrlUpdates = [
            [
                'foreignKey' => $fk,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => 'no-effect',
            ],
        ];

        $this->seoUrlPersister->updateSeoUrls($context, 'foo.route', array_column($seoUrlUpdates, 'foreignKey'), $seoUrlUpdates, $this->salesChannel);
        $seoUrls = $this->seoUrlRepository->search(new Criteria(), Context::createDefaultContext())->getEntities();

        static::assertCount(2, $seoUrls);
        $canon = $seoUrls->filterByProperty('isCanonical', true)->first();
        static::assertNotNull($canon);

        static::assertTrue($canon->getIsModified());
        static::assertNotSame('no-effect', $canon->getSeoPathInfo());
    }

    public function testUpdateSeoUrlsShouldMarkSeoUrlAsDeleted(): void
    {
        $category = $this->createCategory(false);
        $this->createSeoUrlInDatabase($category->getId(), $this->salesChannel->getId());

        $seoUrls = $this->generateCategorySeoUrls($category->getId());

        $this->seoUrlPersister->updateSeoUrls(
            Context::createDefaultContext(),
            TestNavigationSeoUrlRoute::ROUTE_NAME,
            [$category->getId()],
            $seoUrls,
            $this->salesChannel
        );

        $seoUrl = $this->getSeoUrlFromDatabase($category->getId());

        static::assertNotNull($seoUrl);
        static::assertTrue($seoUrl->getIsDeleted());
    }

    public function testUpdateSeoUrlsShouldMarkSeoUrlAsNotDeleted(): void
    {
        $isActive = true;
        $category = $this->createCategory($isActive);
        $this->createSeoUrlInDatabase($category->getId(), $this->salesChannel->getId());

        $seoUrls = $this->generateCategorySeoUrls($category->getId());

        $this->seoUrlPersister->updateSeoUrls(
            Context::createDefaultContext(),
            'frontend.navigation.page',
            [$category->getId()],
            $seoUrls,
            $this->salesChannel
        );

        $seoUrl = $this->getSeoUrlFromDatabase($category->getId());

        static::assertNotNull($seoUrl);
        static::assertFalse($seoUrl->getIsDeleted());
    }

    public function testRestoringSeoUrlsClearsTheOrphanedMark(): void
    {
        $foreignKey = Uuid::randomHex();
        $this->persistOrphanedSeoUrl($foreignKey, 'fancy-path');

        $this->updateSeoUrl($foreignKey, 'fancy-path');

        static::assertSame([null], $this->getOrphanedMarks());
    }

    public function testTakingOverTheSeoUrlOfAnotherEntityClearsTheOrphanedMark(): void
    {
        $this->persistOrphanedSeoUrl(Uuid::randomHex(), 'fancy-path');

        $this->updateSeoUrl(Uuid::randomHex(), 'fancy-path');

        static::assertSame([null], $this->getOrphanedMarks());
    }

    public function testUpdaterDoesNotTouchOtherUrlsFromOtherSalesChannels(): void
    {
        $category = $this->createCategory(true);

        $this->seoUrlRepository->create([
            [
                'foreignKey' => $category->getId(),
                'routeName' => 'frontend.navigation.page',
                'pathInfo' => \sprintf('navigation/%s', $category->getId()),
                'seoPathInfo' => 'FancyCategory',
                'isCanonical' => true,
                'isDeleted' => false,
                'salesChannelId' => $this->salesChannel->getId(),
            ],
        ], Context::createDefaultContext());

        $otherSalesChannelId = $this->createSalesChannel([
            'domains' => [
                [
                    'languageId' => Defaults::LANGUAGE_SYSTEM,
                    'currencyId' => Defaults::CURRENCY,
                    'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                    'url' => 'http://second',
                ],
            ],
        ])['id'];

        $otherSalesChannels = $this->salesChannelRepository
            ->search(new Criteria([$otherSalesChannelId]), Context::createDefaultContext())
            ->getEntities();
        static::assertInstanceOf(SalesChannelEntity::class, $otherSalesChannels->first());

        $this->seoUrlPersister->updateSeoUrls(
            Context::createDefaultContext(),
            'frontend.navigation.page',
            [$category->getId()],
            [],
            $otherSalesChannels->first()
        );

        $seoUrl = $this->getSeoUrlFromDatabase($category->getId());

        static::assertNotNull($seoUrl);
        static::assertFalse($seoUrl->getIsDeleted());
    }

    public function testMarkingSeoUrlsAsDeletedLeavesOtherRoutesOfTheSameEntityAlone(): void
    {
        $category = $this->createCategory(true);
        $this->createSeoUrlInDatabase($category->getId(), $this->salesChannel->getId());
        $this->createSeoUrlOfAnotherRoute($category->getId(), isDeleted: false);

        $this->seoUrlPersister->updateSeoUrls(
            Context::createDefaultContext(),
            TestNavigationSeoUrlRoute::ROUTE_NAME,
            [$category->getId()],
            [],
            $this->salesChannel
        );

        static::assertSame(
            [self::ANOTHER_ROUTE_NAME => false, TestNavigationSeoUrlRoute::ROUTE_NAME => true],
            $this->getDeletedFlagsByRouteName($category->getId())
        );
    }

    public function testRestoringSeoUrlsLeavesDeletedSeoUrlsOfOtherRoutesOfTheSameEntityAlone(): void
    {
        $category = $this->createCategory(true);
        $this->createSeoUrlInDatabase($category->getId(), $this->salesChannel->getId());
        $this->createSeoUrlOfAnotherRoute($category->getId(), isDeleted: true);

        $this->seoUrlPersister->updateSeoUrls(
            Context::createDefaultContext(),
            TestNavigationSeoUrlRoute::ROUTE_NAME,
            [$category->getId()],
            [[
                'foreignKey' => $category->getId(),
                'pathInfo' => \sprintf('test/%s', $category->getId()),
                'seoPathInfo' => 'FancyCategory',
                'salesChannelId' => $this->salesChannel->getId(),
                'isCanonical' => true,
                'isModified' => false,
                'isDeleted' => false,
            ]],
            $this->salesChannel
        );

        static::assertSame(
            [self::ANOTHER_ROUTE_NAME => true, TestNavigationSeoUrlRoute::ROUTE_NAME => false],
            $this->getDeletedFlagsByRouteName($category->getId())
        );
    }

    public function testChangedPathInfoIsRetargetedOnEveryRowOfTheEntity(): void
    {
        $category = $this->createCategory(true);
        $this->createSeoUrlInDatabase($category->getId(), $this->salesChannel->getId());
        $this->seoUrlRepository->create([[
            'foreignKey' => $category->getId(),
            'routeName' => TestNavigationSeoUrlRoute::ROUTE_NAME,
            'pathInfo' => \sprintf('test/%s', $category->getId()),
            'salesChannelId' => $this->salesChannel->getId(),
            'seoPathInfo' => 'MerchantCategory',
            'isCanonical' => null,
            'isModified' => true,
            'isDeleted' => false,
        ]], Context::createDefaultContext());

        $retargetedPathInfo = \sprintf('retargeted/%s', $category->getId());

        $this->seoUrlPersister->updateSeoUrls(
            Context::createDefaultContext(),
            TestNavigationSeoUrlRoute::ROUTE_NAME,
            [$category->getId()],
            [[
                'foreignKey' => $category->getId(),
                'pathInfo' => $retargetedPathInfo,
                'seoPathInfo' => 'FancyCategory',
                'salesChannelId' => $this->salesChannel->getId(),
                'isCanonical' => true,
                'isModified' => false,
                'isDeleted' => false,
            ]],
            $this->salesChannel
        );

        static::assertSame([
            ['seoPathInfo' => 'FancyCategory', 'pathInfo' => $retargetedPathInfo, 'isCanonical' => true, 'isModified' => false],
            ['seoPathInfo' => 'MerchantCategory', 'pathInfo' => $retargetedPathInfo, 'isCanonical' => null, 'isModified' => true],
        ], $this->getSeoUrlsOfCategory($category->getId()));
    }

    public function testUpdateSeoUrlForDifferentSalesChannelsWithSameSeoPathInfo(): void
    {
        $context = Context::createDefaultContext();

        $salesChannels = [
            ['id' => Uuid::randomHex(), 'name' => 'test a'],
            ['id' => Uuid::randomHex(), 'name' => 'test b'],
        ];
        foreach ($salesChannels as $sc) {
            $this->createStorefrontSalesChannelContext($sc['id'], $sc['name']);
        }

        $fk = Uuid::randomHex();
        $seoPaths = ['fancy-path', 'fancy-path-2'];

        foreach ($seoPaths as $seoPath) {
            foreach ($salesChannels as $sc) {
                $seoUrlUpdates = [[
                    'foreignKey' => $fk,
                    'salesChannelId' => $sc['id'],
                    'pathInfo' => 'normal/path',
                    'seoPathInfo' => $seoPath,
                    'isCanonical' => true,
                ]];
                $fks = array_column($seoUrlUpdates, 'foreignKey');
                $this->seoUrlPersister->updateSeoUrls($context, 'r', $fks, $seoUrlUpdates, $this->salesChannel);
            }
        }

        $criteria = (new Criteria())->addFilter(new EqualsFilter('routeName', 'r'));
        $result = $this->seoUrlRepository->search($criteria, $context)->getEntities();
        static::assertInstanceOf(SeoUrlCollection::class, $result);
        static::assertCount(4, $result);

        $canonicalUrls = $result->filterByProperty('isCanonical', true);
        static::assertCount(2, $canonicalUrls);

        foreach ($canonicalUrls as $url) {
            static::assertSame('fancy-path-2', $url->getSeoPathInfo());
            static::assertContains($url->getSalesChannelId(), array_column($salesChannels, 'id'));
        }

        $notCanonicalUrls = $result->filterByProperty('isCanonical', null);
        static::assertCount(2, $notCanonicalUrls);

        foreach ($notCanonicalUrls as $url) {
            static::assertSame('fancy-path', $url->getSeoPathInfo());
            static::assertContains($url->getSalesChannelId(), array_column($salesChannels, 'id'));
        }
    }

    public function testUpdateSeoUrlsOfOneSalesChannelLeavesTheUrlsOfOtherSalesChannelsAlone(): void
    {
        $context = Context::createDefaultContext();

        $salesChannelAId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelAId, 'test a');
        $salesChannelBId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelBId, 'test b');

        $fk = Uuid::randomHex();
        $this->seoUrlPersister->updateSeoUrls($context, 'r', [$fk], [
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelAId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'old-a'],
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelBId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'old-b'],
        ], $this->salesChannel);

        $this->seoUrlPersister->updateSeoUrls($context, 'r', [$fk], [
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelAId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'new-a'],
        ], $this->salesChannel);

        static::assertEquals(
            [
                $salesChannelAId => ['old-a' => false, 'new-a' => true],
                $salesChannelBId => ['old-b' => true],
            ],
            $this->getSeoPathInfosBySalesChannel($fk)
        );
    }

    public function testUpdateSeoUrlsOfSeveralSalesChannelsInOneCallKeepsThePreviousUrlOfEachSalesChannel(): void
    {
        $context = Context::createDefaultContext();

        $salesChannelAId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelAId, 'test a');
        $salesChannelBId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelBId, 'test b');

        $fk = Uuid::randomHex();
        $this->seoUrlPersister->updateSeoUrls($context, 'r', [$fk], [
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelAId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'old-a'],
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelBId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'old-b'],
        ], $this->salesChannel);

        $this->seoUrlPersister->updateSeoUrls($context, 'r', [$fk], [
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelAId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'new-a'],
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelBId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'new-b'],
        ], $this->salesChannel);

        static::assertEquals(
            [
                $salesChannelAId => ['old-a' => false, 'new-a' => true],
                $salesChannelBId => ['old-b' => false, 'new-b' => true],
            ],
            $this->getSeoPathInfosBySalesChannel($fk)
        );
    }

    public function testUpdateSeoUrlsOfSeveralSalesChannelsInOneCallMarksTheUrlsOfEachSalesChannelAsNotDeleted(): void
    {
        $context = Context::createDefaultContext();

        $salesChannelAId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelAId, 'test a');
        $salesChannelBId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelBId, 'test b');

        $fk = Uuid::randomHex();
        $this->seoUrlPersister->updateSeoUrls($context, 'r', [$fk], [
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelAId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'path-a'],
            ['foreignKey' => $fk, 'salesChannelId' => $salesChannelBId, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'path-b'],
        ], $this->salesChannel);

        $criteria = (new Criteria())->addFilter(new EqualsFilter('foreignKey', $fk));
        $deletedBySalesChannel = [];
        foreach ($this->seoUrlRepository->search($criteria, $context)->getEntities() as $seoUrl) {
            $deletedBySalesChannel[(string) $seoUrl->getSalesChannelId()] = $seoUrl->getIsDeleted();
        }

        static::assertEquals([$salesChannelAId => false, $salesChannelBId => false], $deletedBySalesChannel);
    }

    public function testMultilingualIsolationCase(): void
    {
        /** @var EntityRepository<ProductCollection> $productRepository */
        $productRepository = static::getContainer()->get('product.repository');
        /** @var EntityRepository<SeoUrlCollection> $seoUrlRepository */
        $seoUrlRepository = static::getContainer()->get('seo_url.repository');

        $context = Context::createDefaultContext();
        $this->ids = new IdsCollection();

        $this->createLanguages($context);
        $languageIds = [self::LANGUAGE_IDS['en'], self::LANGUAGE_IDS['de']];

        $product = (new ProductBuilder($this->ids, 'test'))
            ->name('test a')
            ->price(69)
            ->visibility($this->salesChannel->getId())
            ->build();
        $productRepository->create([$product], $context);

        $seoUrlTemplate = '{{ product.translated.name }}/{{ product.productNumber }}';

        foreach ($languageIds as $languageId) {
            $languageContext = new Context(new SystemSource(), [], Defaults::CURRENCY, [$languageId]);
            $languageContext->setConsiderInheritance(true);

            $productRepository->update([[
                'id' => $product['id'],
                'name' => 'test a',
            ]], $languageContext);

            // Generate SEO URLs with correct context and sales channel
            $seoUrls = $this->seoUrlGenerator->generate(
                [$product['id']],
                $seoUrlTemplate,
                static::getContainer()->get(ProductPageSeoUrlRoute::class),
                $languageContext,
                $this->salesChannel
            );

            $this->seoUrlPersister->updateSeoUrls(
                $languageContext,
                ProductPageSeoUrlRoute::ROUTE_NAME,
                [$product['id']],
                $seoUrls,
                $this->salesChannel
            );
        }

        $seoUrlsAfterFirstLoop = $this->getAllSeoUrlsForProduct($product['id'], $seoUrlRepository);
        static::assertCount(\count($languageIds), $seoUrlsAfterFirstLoop, 'SEO URL should be created for each language');

        foreach ($seoUrlsAfterFirstLoop as $seoUrl) {
            static::assertStringContainsString('test-a', $seoUrl['seoPathInfo'], 'SEO URL should contain "test-a" from first loop');
            static::assertTrue($seoUrl['isCanonical'], 'SEO URLs should be canonical after first loop');
        }

        foreach ($languageIds as $languageId) {
            $languageContext = new Context(new SystemSource(), [], Defaults::CURRENCY, [$languageId]);
            $languageContext->setConsiderInheritance(true);

            $productRepository->update([[
                'id' => $product['id'],
                'name' => 'test b',
            ]], $languageContext);

            // Generate SEO URLs with correct context and sales channel
            $seoUrls = $this->seoUrlGenerator->generate(
                [$product['id']],
                $seoUrlTemplate,
                static::getContainer()->get(ProductPageSeoUrlRoute::class),
                $languageContext,
                $this->salesChannel
            );

            $this->seoUrlPersister->updateSeoUrls(
                $languageContext,
                ProductPageSeoUrlRoute::ROUTE_NAME,
                [$product['id']],
                $seoUrls,
                $this->salesChannel
            );
        }

        $currentCanonicalUrls = $this->getCurrentCanonicalSeoUrls($product['id'], $seoUrlRepository);
        static::assertCount(\count($languageIds), $currentCanonicalUrls, 'New canonical SEO URLs should be created for each language');

        foreach ($currentCanonicalUrls as $seoUrl) {
            static::assertStringContainsString('test-b', $seoUrl['seoPathInfo'], 'New SEO URL should contain "test-b" from second loop');
            static::assertTrue($seoUrl['isCanonical'], 'New SEO URLs should be canonical');
        }

        $obsoleteUrls = $this->getObsoleteSeoUrls($product['id'], $seoUrlRepository);
        static::assertGreaterThanOrEqual(\count($languageIds), \count($obsoleteUrls), 'Old "test a" URLs should be marked as obsolete');

        foreach ($obsoleteUrls as $obsoleteUrl) {
            static::assertStringContainsString('test-a', $obsoleteUrl['seoPathInfo'], 'Obsolete URLs should be the old "test-a" ones');
            static::assertNull($obsoleteUrl['isCanonical'], 'Obsolete URLs should not be canonical');
        }

        $languageRepository = static::getContainer()->get('language.repository');
        $languageRepository->delete([
            ['id' => self::LANGUAGE_IDS['en']],
            ['id' => self::LANGUAGE_IDS['de']],
        ], $context);
    }

    public function testSeoUrlConflictResolution(): void
    {
        /** @var EntityRepository<ProductCollection> $productRepository */
        $productRepository = static::getContainer()->get('product.repository');
        /** @var EntityRepository<SeoUrlCollection> $seoUrlRepository */
        $seoUrlRepository = static::getContainer()->get('seo_url.repository');

        $context = Context::createDefaultContext();
        $this->ids = new IdsCollection();

        $this->createLanguages($context);
        $languageId = self::LANGUAGE_IDS['en'];

        $product1 = (new ProductBuilder($this->ids, 'product1'))
            ->name('Awesome Product')
            ->price(99)
            ->visibility($this->salesChannel->getId())
            ->build();

        $product2 = (new ProductBuilder($this->ids, 'product2'))
            ->name('Different Product')
            ->price(49)
            ->visibility($this->salesChannel->getId())
            ->build();

        $languageContext = new Context(new SystemSource(), [], Defaults::CURRENCY, [$languageId]);
        $languageContext->setConsiderInheritance(true);

        $productRepository->create([$product1, $product2], $context);

        $productRepository->update([[
            'id' => $product1['id'],
            'name' => 'Awesome Product',
        ]], $languageContext);

        $productRepository->update([[
            'id' => $product2['id'],
            'name' => 'Different Product',
        ]], $languageContext);

        $seoUrlTemplate = '{{ product.translated.name }}/test';

        $seoUrls = $this->seoUrlGenerator->generate(
            [$product1['id']],
            $seoUrlTemplate,
            static::getContainer()->get(ProductPageSeoUrlRoute::class),
            $languageContext,
            $this->salesChannel
        );

        $this->seoUrlPersister->updateSeoUrls(
            $languageContext,
            ProductPageSeoUrlRoute::ROUTE_NAME,
            [$product1['id']],
            $seoUrls,
            $this->salesChannel
        );

        $productRepository->update([[
            'id' => $product1['id'],
            'name' => 'Awesome Product Updated', // Creates new canonical, old becomes obsolete
        ]], $languageContext);

        $updatedSeoUrls = $this->seoUrlGenerator->generate(
            [$product1['id']],
            $seoUrlTemplate,
            static::getContainer()->get(ProductPageSeoUrlRoute::class),
            $languageContext,
            $this->salesChannel
        );

        $this->seoUrlPersister->updateSeoUrls(
            $languageContext,
            ProductPageSeoUrlRoute::ROUTE_NAME,
            [$product1['id']],
            $updatedSeoUrls,
            $this->salesChannel
        );

        $product1SeoUrls = $this->getAllSeoUrlsForProduct($product1['id'], $seoUrlRepository);
        static::assertCount(2, $product1SeoUrls, 'Product 1 should have 2 SEO URLs (canonical + obsolete)');

        $product1CanonicalUrl = null;
        $product1ObsoleteUrl = null;
        foreach ($product1SeoUrls as $seoUrl) {
            if ($seoUrl['isCanonical']) {
                $product1CanonicalUrl = $seoUrl;
            } else {
                $product1ObsoleteUrl = $seoUrl;
            }
        }

        static::assertNotNull($product1CanonicalUrl, 'Product 1 should have a canonical URL');
        static::assertNotNull($product1ObsoleteUrl, 'Product 1 should have an obsolete URL');
        static::assertStringContainsString('Awesome-Product-Updated', $product1CanonicalUrl['seoPathInfo']);
        static::assertStringContainsString('Awesome-Product', $product1ObsoleteUrl['seoPathInfo']);

        $productRepository->update([[
            'id' => $product2['id'],
            'name' => 'Awesome Product Updated', // Same name = same SEO path
        ]], $languageContext);

        $product2SeoUrls = $this->seoUrlGenerator->generate(
            [$product2['id']],
            $seoUrlTemplate,
            static::getContainer()->get(ProductPageSeoUrlRoute::class),
            $languageContext,
            $this->salesChannel
        );

        $this->seoUrlPersister->updateSeoUrls(
            $languageContext,
            ProductPageSeoUrlRoute::ROUTE_NAME,
            [$product2['id']],
            $product2SeoUrls,
            $this->salesChannel
        );

        $product1SeoUrlsAfterConflict = $this->getAllSeoUrlsForProduct($product1['id'], $seoUrlRepository);
        $product2SeoUrlsAfterConflict = $this->getAllSeoUrlsForProduct($product2['id'], $seoUrlRepository);

        $product1NewCanonical = null;
        $product1ObsoleteUrls = [];
        foreach ($product1SeoUrlsAfterConflict as $seoUrl) {
            if ($seoUrl['isCanonical']) {
                $product1NewCanonical = $seoUrl;
            } else {
                $product1ObsoleteUrls[] = $seoUrl;
            }
        }

        static::assertNotNull($product1NewCanonical, 'Product 1 should have a canonical URL');
        static::assertStringContainsString('Awesome-Product', $product1NewCanonical['seoPathInfo']);
        static::assertCount(0, $product1ObsoleteUrls);

        $product2Canonical = null;
        foreach ($product2SeoUrlsAfterConflict as $seoUrl) {
            if ($seoUrl['isCanonical']) {
                $product2Canonical = $seoUrl;
            }
        }

        static::assertNotNull($product2Canonical, 'Product 2 should have a canonical URL');
        static::assertStringContainsString(
            'Awesome-Product-Updated',
            $product2Canonical['seoPathInfo'],
            'Product 2 should have taken over the conflicting path'
        );

        $languageRepository = static::getContainer()->get('language.repository');
        $languageRepository->delete([
            ['id' => self::LANGUAGE_IDS['en']],
            ['id' => self::LANGUAGE_IDS['de']],
        ], $context);
    }

    public function testRestoreCanonicalDoesNotDuplicateAcrossSameLanguageSalesChannels(): void
    {
        /** @var EntityRepository<ProductCollection> $productRepository */
        $productRepository = static::getContainer()->get('product.repository');

        $context = Context::createDefaultContext();
        $this->ids = new IdsCollection();

        $salesChannelAId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelAId, 'channel-a');
        $salesChannelA = $this->salesChannelRepository->search(new Criteria([$salesChannelAId]), $context)->getEntities()->first();
        static::assertInstanceOf(SalesChannelEntity::class, $salesChannelA);

        $salesChannelBId = Uuid::randomHex();
        $this->createStorefrontSalesChannelContext($salesChannelBId, 'channel-b');
        $salesChannelB = $this->salesChannelRepository->search(new Criteria([$salesChannelBId]), $context)->getEntities()->first();
        static::assertInstanceOf(SalesChannelEntity::class, $salesChannelB);

        $product = (new ProductBuilder($this->ids, 'p1'))
            ->name('Old Name')
            ->price(10)
            ->visibility($salesChannelAId)
            ->visibility($salesChannelBId)
            ->build();
        $productRepository->create([$product], $context);
        $productId = $product['id'];

        $template = '{{ product.translated.name }}';
        $route = static::getContainer()->get(ProductPageSeoUrlRoute::class);

        $this->seoUrlPersister->updateSeoUrls(
            $context,
            ProductPageSeoUrlRoute::ROUTE_NAME,
            [$productId],
            $this->seoUrlGenerator->generate([$productId], $template, $route, $context, $salesChannelA),
            $salesChannelA
        );

        $productRepository->update([['id' => $productId, 'name' => 'Shared Name']], $context);

        $this->seoUrlPersister->updateSeoUrls(
            $context,
            ProductPageSeoUrlRoute::ROUTE_NAME,
            [$productId],
            $this->seoUrlGenerator->generate([$productId], $template, $route, $context, $salesChannelA),
            $salesChannelA
        );

        $this->seoUrlPersister->updateSeoUrls(
            $context,
            ProductPageSeoUrlRoute::ROUTE_NAME,
            [$productId],
            $this->seoUrlGenerator->generate([$productId], $template, $route, $context, $salesChannelB),
            $salesChannelB
        );

        $sharedCriteria = new Criteria();
        $sharedCriteria->addFilter(new EqualsFilter('foreignKey', $productId));
        $sharedCriteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelBId));
        $sharedCriteria->addFilter(new EqualsFilter('isCanonical', true));
        $sharedCanonical = $this->seoUrlRepository->search($sharedCriteria, $context)->getEntities()->first();
        static::assertInstanceOf(SeoUrlEntity::class, $sharedCanonical);
        $sharedPath = $sharedCanonical->getSeoPathInfo();

        $otherProductId = Uuid::randomHex();
        $this->seoUrlPersister->updateSeoUrls(
            $context,
            ProductPageSeoUrlRoute::ROUTE_NAME,
            [$otherProductId],
            [[
                'foreignKey' => $otherProductId,
                'pathInfo' => 'normal/path',
                'seoPathInfo' => $sharedPath,
            ]],
            $salesChannelA
        );

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('foreignKey', $productId));
        $criteria->addFilter(new EqualsFilter('isCanonical', true));
        $canonicals = $this->seoUrlRepository->search($criteria, $context)->getEntities();

        static::assertCount(2, $canonicals);

        $canonicalChannelIds = [];
        foreach ($canonicals as $canonical) {
            static::assertSame($sharedPath, $canonical->getSeoPathInfo());
            $canonicalChannelIds[] = $canonical->getSalesChannelId();
        }
        sort($canonicalChannelIds);

        $expectedChannelIds = [$salesChannelAId, $salesChannelBId];
        sort($expectedChannelIds);
        static::assertSame($expectedChannelIds, $canonicalChannelIds);
    }

    public function testUpdateSeoUrlsWithoutSalesChannelReplacesTheCanonicalUrlWithoutSalesChannel(): void
    {
        $context = Context::createDefaultContext();

        $fk = Uuid::randomHex();
        $this->seoUrlPersister->updateSeoUrls($context, 'r', [$fk], [
            ['foreignKey' => $fk, 'salesChannelId' => null, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'old'],
        ], $this->salesChannel);

        $this->seoUrlPersister->updateSeoUrls($context, 'r', [$fk], [
            ['foreignKey' => $fk, 'salesChannelId' => null, 'pathInfo' => 'normal/path', 'seoPathInfo' => 'new'],
        ], $this->salesChannel);

        static::assertEquals(
            ['' => ['old' => false, 'new' => true]],
            $this->getSeoPathInfosBySalesChannel($fk)
        );
    }

    private function persistOrphanedSeoUrl(string $foreignKey, string $seoPathInfo): void
    {
        $this->updateSeoUrl($foreignKey, $seoPathInfo);
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE seo_url SET orphaned_at = NOW(3)');
    }

    private function updateSeoUrl(string $foreignKey, string $seoPathInfo): void
    {
        $this->seoUrlPersister->updateSeoUrls(
            Context::createDefaultContext(),
            'foo.route',
            [$foreignKey],
            [['foreignKey' => $foreignKey, 'pathInfo' => 'normal/path', 'seoPathInfo' => $seoPathInfo, 'salesChannelId' => $this->salesChannel->getId(), 'isDeleted' => false]],
            $this->salesChannel
        );
    }

    /**
     * @return list<mixed>
     */
    private function getOrphanedMarks(): array
    {
        return static::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT orphaned_at FROM seo_url');
    }

    private function createLanguages(Context $context): void
    {
        $languages = [[
            'id' => self::LANGUAGE_IDS['en'],
            'name' => 'TestEnglish',
            'locale' => [
                'id' => $this->ids->create('locale-en'),
                'name' => 'TestEnglish',
                'territory' => 'TestEngland',
                'code' => 'en-GB-test',
            ],
            'active' => true,
            'translationCodeId' => $this->ids->get('locale-en'),
        ], [
            'id' => self::LANGUAGE_IDS['de'],
            'name' => 'TestGerman',
            'locale' => [
                'id' => $this->ids->create('locale-de'),
                'name' => 'TestGerman',
                'territory' => 'TestGermany',
                'code' => 'de-DE-test',
            ],
            'active' => true,
            'translationCodeId' => $this->ids->get('locale-de'),
        ]];

        $this->getContainer()->get('language.repository')->create($languages, $context);
    }

    /**
     * @param EntityRepository<SeoUrlCollection> $seoUrlRepository
     *
     * @return array<array{seoPathInfo: string, isCanonical: bool|null, isDeleted: bool, languageId: string}>
     */
    private function getAllSeoUrlsForProduct(string $productId, EntityRepository $seoUrlRepository): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('foreignKey', $productId));
        $criteria->addFilter(new EqualsFilter('routeName', ProductPageSeoUrlRoute::ROUTE_NAME));
        $criteria->addFilter(new EqualsAnyFilter('languageId', self::LANGUAGE_IDS));

        $seoUrls = $seoUrlRepository->search($criteria, Context::createDefaultContext())->getEntities();
        static::assertInstanceOf(SeoUrlCollection::class, $seoUrls);

        return $seoUrls->map(static fn (SeoUrlEntity $url): array => [
            'seoPathInfo' => $url->getSeoPathInfo(),
            'isCanonical' => $url->getIsCanonical(),
            'isDeleted' => $url->getIsDeleted(),
            'languageId' => $url->getLanguageId(),
        ]);
    }

    /**
     * @param EntityRepository<SeoUrlCollection> $seoUrlRepository
     *
     * @return array<array{seoPathInfo: string, isCanonical: bool|null, isDeleted: bool, languageId: string}>
     */
    private function getCurrentCanonicalSeoUrls(string $productId, EntityRepository $seoUrlRepository): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('foreignKey', $productId));
        $criteria->addFilter(new EqualsFilter('routeName', ProductPageSeoUrlRoute::ROUTE_NAME));
        $criteria->addFilter(new EqualsFilter('isCanonical', true));
        $criteria->addFilter(new EqualsFilter('isDeleted', false));
        $criteria->addFilter(new EqualsAnyFilter('languageId', self::LANGUAGE_IDS));

        $seoUrls = $seoUrlRepository->search($criteria, Context::createDefaultContext())->getEntities();
        static::assertInstanceOf(SeoUrlCollection::class, $seoUrls);

        return $seoUrls->map(static fn (SeoUrlEntity $url): array => [
            'seoPathInfo' => $url->getSeoPathInfo(),
            'isCanonical' => $url->getIsCanonical(),
            'isDeleted' => $url->getIsDeleted(),
            'languageId' => $url->getLanguageId(),
        ]);
    }

    /**
     * @param EntityRepository<SeoUrlCollection> $seoUrlRepository
     *
     * @return array<array{seoPathInfo: string, isCanonical: bool|null, isDeleted: bool, languageId: string}>
     */
    private function getObsoleteSeoUrls(string $productId, EntityRepository $seoUrlRepository): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('foreignKey', $productId));
        $criteria->addFilter(new EqualsFilter('routeName', ProductPageSeoUrlRoute::ROUTE_NAME));
        $criteria->addFilter(new EqualsFilter('isCanonical', null));
        $criteria->addFilter(new EqualsAnyFilter('languageId', self::LANGUAGE_IDS));

        $seoUrls = $seoUrlRepository->search($criteria, Context::createDefaultContext())->getEntities();
        static::assertInstanceOf(SeoUrlCollection::class, $seoUrls);

        return $seoUrls->map(static fn (SeoUrlEntity $url): array => [
            'seoPathInfo' => $url->getSeoPathInfo(),
            'isCanonical' => $url->getIsCanonical(),
            'isDeleted' => $url->getIsDeleted(),
            'languageId' => $url->getLanguageId(),
        ]);
    }

    private function createCategory(bool $active): CategoryEntity
    {
        $id = Uuid::randomHex();

        $this->categoryRepository->create([[
            'id' => $id,
            'active' => $active,
            'name' => 'FancyCategory',
        ]], Context::createDefaultContext());

        $first = $this->categoryRepository->search(new Criteria([$id]), Context::createDefaultContext())
            ->getEntities()
            ->first();
        static::assertInstanceOf(CategoryEntity::class, $first);

        return $first;
    }

    private function getSeoUrlFromDatabase(string $categoryId): ?SeoUrlEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('foreignKey', $categoryId));

        return $this->seoUrlRepository->search($criteria, Context::createDefaultContext())
            ->getEntities()
            ->first();
    }

    private function createSeoUrlInDatabase(string $categoryId, string $salesChannelId): void
    {
        $this->seoUrlRepository->create([
            [
                'foreignKey' => $categoryId,
                'routeName' => TestNavigationSeoUrlRoute::ROUTE_NAME,
                'pathInfo' => \sprintf('test/%s', $categoryId),
                'salesChannelId' => $salesChannelId,
                'seoPathInfo' => 'FancyCategory',
                'isCanonical' => true,
                'isDeleted' => false,
            ],
        ], Context::createDefaultContext());
    }

    private function createSeoUrlOfAnotherRoute(string $categoryId, bool $isDeleted): void
    {
        $this->seoUrlRepository->create([
            [
                'foreignKey' => $categoryId,
                'routeName' => self::ANOTHER_ROUTE_NAME,
                'pathInfo' => \sprintf('another/%s', $categoryId),
                'salesChannelId' => $this->salesChannel->getId(),
                'seoPathInfo' => 'AnotherPath',
                'isCanonical' => true,
                'isDeleted' => $isDeleted,
            ],
        ], Context::createDefaultContext());
    }

    /**
     * @return array<string, bool>
     */
    private function getDeletedFlagsByRouteName(string $categoryId): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('foreignKey', $categoryId));

        $flags = [];
        foreach ($this->seoUrlRepository->search($criteria, Context::createDefaultContext())->getEntities() as $seoUrl) {
            $flags[$seoUrl->getRouteName()] = $seoUrl->getIsDeleted();
        }

        ksort($flags);

        return $flags;
    }

    /**
     * @return list<array{seoPathInfo: string, pathInfo: string, isCanonical: bool|null, isModified: bool}>
     */
    private function getSeoUrlsOfCategory(string $categoryId): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('foreignKey', $categoryId));
        $criteria->addSorting(new FieldSorting('seoPathInfo'));

        return array_values($this->seoUrlRepository->search($criteria, Context::createDefaultContext())->getEntities()->map(
            static fn (SeoUrlEntity $seoUrl): array => [
                'seoPathInfo' => $seoUrl->getSeoPathInfo(),
                'pathInfo' => $seoUrl->getPathInfo(),
                'isCanonical' => $seoUrl->getIsCanonical(),
                'isModified' => $seoUrl->getIsModified(),
            ]
        ));
    }

    /**
     * @return array<string, array<string, bool>> seo path infos with their canonical flag, grouped by sales channel id
     */
    private function getSeoPathInfosBySalesChannel(string $foreignKey): array
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('foreignKey', $foreignKey));

        $seoPathInfos = [];
        foreach ($this->seoUrlRepository->search($criteria, Context::createDefaultContext())->getEntities() as $seoUrl) {
            $seoPathInfos[(string) $seoUrl->getSalesChannelId()][$seoUrl->getSeoPathInfo()] = (bool) $seoUrl->getIsCanonical();
        }

        return $seoPathInfos;
    }

    private function findRandomSalesChannel(): SalesChannelEntity
    {
        $salesChannel = $this->salesChannelRepository
            ->search(
                (new Criteria())->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))->setLimit(1),
                Context::createDefaultContext()
            )
            ->getEntities()->first();

        if ($salesChannel === null) {
            static::markTestSkipped('Sales channel with type of storefront is required');
        }

        return $salesChannel;
    }

    /**
     * @return iterable<SeoUrlEntity>
     */
    private function generateCategorySeoUrls(string $categoryId): iterable
    {
        $salesChannel = $this->findRandomSalesChannel();

        $navigation = static::getContainer()->get(TestNavigationSeoUrlRoute::class);
        static::assertInstanceOf(SeoUrlRouteInterface::class, $navigation);

        return $this->seoUrlGenerator->generate(
            [$categoryId],
            'mytemplate',
            $navigation,
            Context::createDefaultContext(),
            $salesChannel
        );
    }
}
