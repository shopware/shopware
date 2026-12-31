<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\CmsPageCollection;
use Shopware\Core\Content\Cms\CmsPageDefinition;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Content\Cms\DataResolver\CmsSlotsDataResolver;
use Shopware\Core\Content\Cms\SalesChannel\SalesChannelCmsPageLoader;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SalesChannelCmsPageLoader::class)]
class SalesChannelCmsPageLoaderTest extends TestCase
{
    public function testLoadCmsPagesInRightOrder(): void
    {
        $cmsPages = $this->getCmsPagesWithTestData();

        $cmsPageRepository = new StaticEntityRepository([$cmsPages], new CmsPageDefinition());

        $loader = new SalesChannelCmsPageLoader(
            $cmsPageRepository,
            static::createStub(CmsSlotsDataResolver::class),
            static::createStub(EventDispatcher::class),
            static::createStub(CacheTagCollector::class),
        );

        $result = $loader->load(new Request(), new Criteria(), Generator::generateSalesChannelContext());

        $elements = $result->getEntities()->getElements();
        static::assertContainsOnlyInstancesOf(CmsPageEntity::class, $elements);

        $this->assertCmsPage1($elements['page-1']);

        // empty cms page without sections
        static::assertNull($elements['page-2']->getSections());
    }

    public function testLoadWithOverriddenConfig(): void
    {
        $cmsPages = $this->getCmsPagesWithTestData();
        $cmsPages->remove('page-2');

        $cmsPageRepository = new StaticEntityRepository([$cmsPages], new CmsPageDefinition());

        $loader = new SalesChannelCmsPageLoader(
            $cmsPageRepository,
            static::createStub(CmsSlotsDataResolver::class),
            static::createStub(EventDispatcher::class),
            static::createStub(CacheTagCollector::class),
        );

        $config = [
            'page-1' => [
                'slot-1' => [
                    'key' => [
                        'value' => [
                            'value-4',
                        ],
                    ],
                    'key-2' => ['overridden value'],
                    'additional-key' => 'additional value',
                ],
            ],
        ];

        $result = $loader->load(
            new Request(),
            new Criteria(),
            Generator::generateSalesChannelContext(),
            $config
        );

        $page = $result->getEntities()->getElements()['page-1'];
        static::assertInstanceOf(CmsPageEntity::class, $page);

        $section = $page->getSections()?->get('section-1');
        static::assertInstanceOf(CmsSectionEntity::class, $section);

        $block = $section->getBlocks()?->get('block-2');
        static::assertInstanceOf(CmsBlockEntity::class, $block);

        $slot = $block->getSlots()?->get('slot-1');
        static::assertInstanceOf(CmsSlotEntity::class, $slot);

        $config = $slot->getConfig();
        static::assertIsArray($config);
        static::assertSame([
            'translated' => 'original value',
            'key' => [
                'value' => [
                    'value-4',
                ],
                'source' => 'static',
            ],
            'key-2' => ['overridden value'],
            'additional-key' => 'additional value',
        ], $config);
    }

    public function testCachesStaticLayoutAndIsolatesSlotOverridesAcrossCalls(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $cmsPages = $this->getCmsPagesWithTestData();
        $cmsPages->remove('page-2');

        $cmsPageRepository = new StaticEntityRepository([$cmsPages], new CmsPageDefinition());

        $loader = new SalesChannelCmsPageLoader(
            $cmsPageRepository,
            static::createStub(CmsSlotsDataResolver::class),
            static::createStub(EventDispatcher::class),
            static::createStub(CacheTagCollector::class),
            $cache,
        );

        $context1 = Generator::generateSalesChannelContext();
        $firstResult = $loader->load(
            new Request(),
            new Criteria(['page-1']),
            $context1,
            [
                'page-1' => [
                    'slot-1' => [
                        'key-2' => ['overridden on first call'],
                    ],
                ],
            ],
        );

        static::assertCount(1, $cmsPageRepository->searchedCriteria);
        $firstPage = $firstResult->getEntities()->get('page-1');
        static::assertInstanceOf(CmsPageEntity::class, $firstPage);
        $this->assertCmsPage1($firstPage);
        static::assertSame(
            ['overridden on first call'],
            $firstPage->getSections()?->get('section-1')?->getBlocks()?->get('block-2')?->getSlots()?->get('slot-1')?->getConfig()['key-2'] ?? null,
        );

        // Second call hits cache, preserves sorted order, uses current criteria/context, and has clean un-mutated slot config
        $context2 = Generator::generateSalesChannelContext();
        $criteria2 = new Criteria(['page-1']);
        $criteria2->setTitle('second-call');
        $secondResult = $loader->load(
            new Request(),
            $criteria2,
            $context2,
        );

        static::assertCount(1, $cmsPageRepository->searchedCriteria);
        static::assertSame($criteria2, $secondResult->getCriteria());
        static::assertSame($context2->getContext(), $secondResult->getContext());

        $secondPage = $secondResult->getEntities()->get('page-1');
        static::assertInstanceOf(CmsPageEntity::class, $secondPage);
        $this->assertCmsPage1($secondPage);
        static::assertSame(
            [],
            $secondPage->getSections()?->get('section-1')?->getBlocks()?->get('block-2')?->getSlots()?->get('slot-1')?->getConfig()['key-2'] ?? null,
        );

        // Third call hits cache and applies its own override independently
        $thirdResult = $loader->load(
            new Request(),
            new Criteria(['page-1']),
            $context2,
            [
                'page-1' => [
                    'slot-1' => [
                        'key-2' => ['overridden on third call'],
                    ],
                ],
            ],
        );

        static::assertCount(1, $cmsPageRepository->searchedCriteria);
        $thirdPage = $thirdResult->getEntities()->get('page-1');
        static::assertInstanceOf(CmsPageEntity::class, $thirdPage);
        static::assertSame(
            ['overridden on third call'],
            $thirdPage->getSections()?->get('section-1')?->getBlocks()?->get('block-2')?->getSlots()?->get('slot-1')?->getConfig()['key-2'] ?? null,
        );
    }

    public function testCacheInvalidatedByLayoutAndCmsTags(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $cmsPageRepository = new StaticEntityRepository(
            [
                $this->getCmsPagesWithTestData(),
                $this->getCmsPagesWithTestData(),
                $this->getCmsPagesWithTestData(),
            ],
            new CmsPageDefinition(),
        );

        $loader = new SalesChannelCmsPageLoader(
            $cmsPageRepository,
            static::createStub(CmsSlotsDataResolver::class),
            static::createStub(EventDispatcher::class),
            static::createStub(CacheTagCollector::class),
            $cache,
        );

        $context = Generator::generateSalesChannelContext();

        $loader->load(new Request(), new Criteria(['page-1']), $context);
        $loader->load(new Request(), new Criteria(['page-1']), $context);
        static::assertCount(1, $cmsPageRepository->searchedCriteria);

        $cache->invalidateTags([SalesChannelCmsPageLoader::buildCacheTag('page-1')]);
        $loader->load(new Request(), new Criteria(['page-1']), $context);
        static::assertCount(2, $cmsPageRepository->searchedCriteria);

        $cache->invalidateTags([EntityCacheKeyGenerator::buildCmsTag('page-1')]);
        $loader->load(new Request(), new Criteria(['page-1']), $context);
        static::assertCount(3, $cmsPageRepository->searchedCriteria);
    }

    public function testCacheKeySeparatesLanguageChainAndDomain(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $cmsPageRepository = new StaticEntityRepository(
            [
                $this->getCmsPagesWithTestData(),
                $this->getCmsPagesWithTestData(),
                $this->getCmsPagesWithTestData(),
            ],
            new CmsPageDefinition(),
        );

        $loader = new SalesChannelCmsPageLoader(
            $cmsPageRepository,
            static::createStub(CmsSlotsDataResolver::class),
            static::createStub(EventDispatcher::class),
            static::createStub(CacheTagCollector::class),
            $cache,
        );

        $lang1 = Uuid::randomHex();
        $lang2 = Uuid::randomHex();
        $domain1 = Uuid::randomHex();
        $domain2 = Uuid::randomHex();

        $source = Context::createDefaultContext()->getSource();

        $context1 = Generator::generateSalesChannelContext(
            baseContext: new Context($source, languageIdChain: [$lang1]),
            domainId: $domain1,
        );

        $contextOtherLang = Generator::generateSalesChannelContext(
            baseContext: new Context($source, languageIdChain: [$lang2, $lang1]),
            domainId: $domain1,
        );

        $contextOtherDomain = Generator::generateSalesChannelContext(
            baseContext: new Context($source, languageIdChain: [$lang1]),
            domainId: $domain2,
        );

        $loader->load(new Request(), new Criteria(['page-1']), $context1);
        $loader->load(new Request(), new Criteria(['page-1']), $contextOtherLang);
        $loader->load(new Request(), new Criteria(['page-1']), $contextOtherDomain);
        $loader->load(new Request(), new Criteria(['page-1']), $context1);

        static::assertCount(3, $cmsPageRepository->searchedCriteria);
    }

    /**
     * @param \Closure(): Criteria $criteriaFactory
     * @param \Closure(): SalesChannelContext $contextFactory
     */
    #[DataProvider('nonCacheableCasesProvider')]
    public function testBypassesCacheWhenNotCacheable(\Closure $criteriaFactory, \Closure $contextFactory): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $cmsPageRepository = new StaticEntityRepository(
            [
                $this->getCmsPagesWithTestData(),
                $this->getCmsPagesWithTestData(),
            ],
            new CmsPageDefinition(),
        );

        $loader = new SalesChannelCmsPageLoader(
            $cmsPageRepository,
            static::createStub(CmsSlotsDataResolver::class),
            static::createStub(EventDispatcher::class),
            static::createStub(CacheTagCollector::class),
            $cache,
        );

        $loader->load(new Request(), $criteriaFactory(), $contextFactory());
        $loader->load(new Request(), $criteriaFactory(), $contextFactory());

        static::assertCount(2, $cmsPageRepository->searchedCriteria);
    }

    public static function nonCacheableCasesProvider(): \Generator
    {
        yield 'empty ids' => [
            static fn (): Criteria => new Criteria(),
            static fn (): SalesChannelContext => Generator::generateSalesChannelContext(),
        ];

        yield 'non-live version' => [
            static fn (): Criteria => new Criteria(['page-1']),
            static fn (): SalesChannelContext => Generator::generateSalesChannelContext(
                baseContext: Context::createDefaultContext()->createWithVersionId(Uuid::randomHex()),
            ),
        ];

        yield 'root filter' => [
            static fn (): Criteria => (new Criteria(['page-1']))->addFilter(new EqualsFilter('type', 'landingpage')),
            static fn (): SalesChannelContext => Generator::generateSalesChannelContext(),
        ];

        yield 'slots association filter' => [
            static function (): Criteria {
                $criteria = new Criteria(['page-1']);
                $criteria->getAssociation('sections.blocks')->addFilter(new EqualsAnyFilter('slots.id', ['slot-1']));

                return $criteria;
            },
            static fn (): SalesChannelContext => Generator::generateSalesChannelContext(),
        ];

        yield 'custom association' => [
            static fn (): Criteria => (new Criteria(['page-1']))->addAssociation('categories'),
            static fn (): SalesChannelContext => Generator::generateSalesChannelContext(),
        ];

        yield 'criteria extension' => [
            static function (): Criteria {
                $criteria = new Criteria(['page-1']);
                $criteria->addExtension('custom', new ArrayStruct());

                return $criteria;
            },
            static fn (): SalesChannelContext => Generator::generateSalesChannelContext(),
        ];
    }

    public function testDoesNotCacheEmptySearchResult(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $cmsPageRepository = new StaticEntityRepository(
            [
                new CmsPageCollection(),
                $this->getCmsPagesWithTestData(),
            ],
            new CmsPageDefinition(),
        );

        $loader = new SalesChannelCmsPageLoader(
            $cmsPageRepository,
            static::createStub(CmsSlotsDataResolver::class),
            static::createStub(EventDispatcher::class),
            static::createStub(CacheTagCollector::class),
            $cache,
        );

        $context = Generator::generateSalesChannelContext();

        $first = $loader->load(new Request(), new Criteria(['page-1']), $context);
        static::assertCount(0, $first->getEntities());

        $second = $loader->load(new Request(), new Criteria(['page-1']), $context);
        static::assertCount(2, $second->getEntities());
        static::assertCount(2, $cmsPageRepository->searchedCriteria);
    }

    private function assertCmsPage1(CmsPageEntity $cmsPage): void
    {
        $cmsPage = json_decode((string) json_encode($cmsPage), true);

        $sections = $cmsPage['sections'];
        static::assertCount(2, $cmsPage['sections']);

        $currentSection = array_shift($sections);
        static::assertSame('section-2', $currentSection['id']);
        static::assertSame(1, $currentSection['position']);
        static::assertNull($currentSection['blocks']);

        $currentSection = array_shift($sections);
        static::assertSame('section-1', $currentSection['id']);
        static::assertSame(2, $currentSection['position']);

        $blocks = $currentSection['blocks'];
        static::assertCount(3, $blocks);

        $currentBlock = array_shift($blocks);
        static::assertSame('block-2', $currentBlock['id']);
        static::assertSame(1, $currentBlock['position']);

        $slots = $currentBlock['slots'];
        static::assertCount(1, $slots);
        static::assertSame('content', $slots[0]['slot']);

        $currentBlock = array_shift($blocks);
        static::assertSame('block-3', $currentBlock['id']);
        static::assertSame(2, $currentBlock['position']);
        static::assertNull($currentBlock['slots']);

        $currentBlock = array_shift($blocks);
        static::assertSame('block-1', $currentBlock['id']);
        static::assertSame(3, $currentBlock['position']);

        $slots = $currentBlock['slots'];
        static::assertCount(3, $slots);
        static::assertSame('content', $slots[0]['slot']);
        static::assertSame('left', $slots[1]['slot']);
        static::assertSame('right', $slots[2]['slot']);
    }

    private function getCmsPagesWithTestData(): CmsPageCollection
    {
        $cmsPage1 = (new CmsPageEntity())->assign([
            'id' => 'page-1',
            'sections' => new CmsSectionCollection([
                (new CmsSectionEntity())->assign([
                    'id' => 'section-1',
                    'position' => 2,
                    'blocks' => new CmsBlockCollection([
                        (new CmsBlockEntity())->assign([
                            'id' => 'block-1',
                            'position' => 3,
                            'slots' => new CmsSlotCollection([
                                (new CmsSlotEntity())->assign([
                                    'id' => 'slot-1',
                                    'slot' => 'left',
                                    'type' => 'foo',
                                    'config' => ['translated' => '1'],
                                    'translated' => [
                                        'config' => ['Config'],
                                    ],
                                ]),
                                (new CmsSlotEntity())->assign([
                                    'id' => 'slot-2',
                                    'slot' => 'right',
                                    'type' => 'foo',
                                    'translated' => [
                                        'config' => ['Config'],
                                    ],
                                ]),
                                (new CmsSlotEntity())->assign([
                                    'id' => 'slot-3',
                                    'slot' => 'content',
                                    'type' => 'foo',
                                ]),
                            ]),
                        ]),
                        (new CmsBlockEntity())->assign([
                            'id' => 'block-2',
                            'position' => 1,
                            'slots' => new CmsSlotCollection([
                                (new CmsSlotEntity())->assign([
                                    'id' => 'slot-1',
                                    'slot' => 'content',
                                    'type' => 'foo',
                                    'config' => [
                                        'translated' => 'original value',
                                        'key' => [
                                            'value' => [
                                                'value-1',
                                                'value-2',
                                                'value-3',
                                            ],
                                            'source' => 'static',
                                        ],
                                        'key-2' => [],
                                    ],
                                ]),
                            ]),
                        ]),
                        (new CmsBlockEntity())->assign([
                            'id' => 'block-3',
                            'position' => 2,
                        ]),
                    ]),
                ]),
                (new CmsSectionEntity())->assign([
                    'id' => 'section-2',
                    'position' => 1,
                ]),
            ]),
        ]);

        $cmsPage2 = (new CmsPageEntity())->assign([
            'id' => 'page-2',
        ]);

        return new CmsPageCollection([$cmsPage1, $cmsPage2]);
    }
}
