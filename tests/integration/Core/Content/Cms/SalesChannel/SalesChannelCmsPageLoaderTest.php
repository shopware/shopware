<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cms\SalesChannel;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Cms\CmsPageEvents;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\SalesChannel\SalesChannelCmsPageLoader;
use Shopware\Core\Content\Cms\SalesChannel\SalesChannelCmsPageLoaderInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
class SalesChannelCmsPageLoaderTest extends TestCase
{
    use SalesChannelFunctionalTestBehaviour;

    /**
     * @var EntityRepository<CategoryCollection>
     */
    private EntityRepository $categoryRepository;

    private SalesChannelCmsPageLoaderInterface $salesChannelCmsPageLoader;

    private SalesChannelContext $salesChannelContext;

    private static string $firstSlotId;

    private static string $secondSlotId;

    private static string $categoryId;

    /**
     * @var array<string, mixed>
     */
    private static array $category;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$firstSlotId = Uuid::randomHex();
        self::$secondSlotId = Uuid::randomHex();
        self::$categoryId = Uuid::randomHex();

        self::$category = [
            'id' => self::$categoryId,
            'name' => 'test category',
            'cmsPage' => [
                'id' => Uuid::randomHex(),
                'name' => 'test page',
                'type' => 'landingpage',
                'sections' => [
                    [
                        'id' => Uuid::randomHex(),
                        'type' => 'default',
                        'position' => 0,
                        'blocks' => [
                            [
                                'type' => 'text',
                                'position' => 0,
                                'slots' => [
                                    [
                                        'id' => self::$firstSlotId,
                                        'type' => 'text',
                                        'slot' => 'content',
                                        'config' => [
                                            'content' => [
                                                'source' => 'static',
                                                'value' => 'initial',
                                            ],
                                        ],
                                    ],
                                    [
                                        'id' => self::$secondSlotId,
                                        'type' => 'text',
                                        'slot' => 'content',
                                        'config' => null,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'slotConfig' => [
                self::$firstSlotId => [
                    'content' => [
                        'source' => 'static',
                        'value' => 'overwrittenByCategory',
                    ],
                ],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->categoryRepository = static::getContainer()->get('category.repository');
        $this->salesChannelCmsPageLoader = static::getContainer()->get(SalesChannelCmsPageLoader::class);

        $this->salesChannelContext = $this->createSalesChannelContext();

        $this->categoryRepository->create([self::$category], $this->salesChannelContext->getContext());
    }

    public function testSlotOverwrite(): void
    {
        $pages = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([self::$category['cmsPage']['id']]),
            $this->salesChannelContext,
            []
        );

        static::assertSame(1, $pages->getTotal());

        $page = $pages->getEntities()->first();
        static::assertNotNull($page);
        $sections = $page->getSections();
        static::assertNotNull($sections);
        $firstSection = $sections->first();
        static::assertNotNull($firstSection);
        $blocks = $firstSection->getBlocks();
        static::assertNotNull($blocks);
        $firstSlot = $blocks->getSlots()->get(self::$firstSlotId);
        static::assertNotNull($firstSlot);

        static::assertEquals(
            self::$category['cmsPage']['sections'][0]['blocks'][0]['slots'][0]['config'],
            $firstSlot->getConfig()
        );

        static::assertEquals(
            new FieldConfigCollection([new FieldConfig('content', 'static', 'initial')]),
            $firstSlot->getFieldConfig()
        );

        $secondSlot = $blocks->getSlots()->get(self::$secondSlotId);
        static::assertNotNull($secondSlot);
        static::assertNull($secondSlot->getConfig());

        // overwrite in category
        $customSlotConfig = [
            (string) self::$category['cmsPage']['sections'][0]['blocks'][0]['slots'][0]['id'] => [
                'content' => [
                    'source' => 'static',
                    'value' => 'overwrite',
                ],
            ],
            (string) self::$category['cmsPage']['sections'][0]['blocks'][0]['slots'][1]['id'] => [
                'content' => [
                    'source' => 'static',
                    'value' => 'overwrite',
                ],
            ],
        ];

        $pages = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([self::$category['cmsPage']['id']]),
            $this->salesChannelContext,
            $customSlotConfig
        );

        static::assertGreaterThanOrEqual(1, $pages->getTotal());

        $page = $pages->getEntities()->first();
        static::assertNotNull($page);
        $sections = $page->getSections();
        static::assertNotNull($sections);
        $firstSection = $sections->first();
        static::assertNotNull($firstSection);
        $blocks = $firstSection->getBlocks();
        static::assertNotNull($blocks);
        $firstSlot = $blocks->getSlots()->get(self::$firstSlotId);
        static::assertNotNull($firstSlot);

        static::assertEquals(
            $customSlotConfig[self::$category['cmsPage']['sections'][0]['blocks'][0]['slots'][0]['id']],
            $firstSlot->getConfig()
        );

        static::assertEquals(
            new FieldConfigCollection([new FieldConfig('content', 'static', 'overwrite')]),
            $firstSlot->getFieldConfig()
        );

        $secondSlot = $blocks->getSlots()->get(self::$secondSlotId);
        static::assertNotNull($secondSlot);
        static::assertSame(
            $customSlotConfig[self::$category['cmsPage']['sections'][0]['blocks'][0]['slots'][1]['id']],
            $secondSlot->getConfig()
        );
    }

    public function testInheritSlotConfig(): void
    {
        $salesChannelContextDe = $this->createSalesChannelContext(
            [
                'languages' => [
                    ['id' => Defaults::LANGUAGE_SYSTEM],
                    ['id' => $this->getDeDeLanguageId()],
                ],
                'domains' => [
                    [
                        'languageId' => $this->getDeDeLanguageId(),
                        'currencyId' => Defaults::CURRENCY,
                        'snippetSetId' => $this->getSnippetSetIdForLocale('de-DE'),
                        'url' => 'http://localhost/de',
                    ],
                ],
            ],
            [
                SalesChannelContextService::LANGUAGE_ID => $this->getDeDeLanguageId(),
            ]
        );

        $pages = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([self::$category['cmsPage']['id']]),
            $salesChannelContextDe
        );

        $config = $pages->getEntities()->first()?->getSections()?->getBlocks()->getSlots()->get(self::$firstSlotId)?->getConfig();
        static::assertNotNull($config);
        static::assertNotCount(0, $config);
    }

    public function testInheritSlotConfigOverwriteByCategory(): void
    {
        $salesChannelContextDe = $this->createSalesChannelContext(
            [
                'languages' => [
                    ['id' => Defaults::LANGUAGE_SYSTEM],
                    ['id' => $this->getDeDeLanguageId()],
                ],
                'domains' => [
                    [
                        'languageId' => $this->getDeDeLanguageId(),
                        'currencyId' => Defaults::CURRENCY,
                        'snippetSetId' => $this->getSnippetSetIdForLocale('de-DE'),
                        'url' => 'http://localhost/de',
                    ],
                ],
            ],
            [
                SalesChannelContextService::LANGUAGE_ID => $this->getDeDeLanguageId(),
            ]
        );

        $criteria = new Criteria([self::$categoryId]);
        $criteria->addAssociation('media');

        $category = $this->categoryRepository->search($criteria, $salesChannelContextDe->getContext())->getEntities()->get(self::$categoryId);
        static::assertNotNull($category);

        $pages = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([self::$category['cmsPage']['id']]),
            $salesChannelContextDe,
            $category->getTranslation('slotConfig')
        );

        $config = $pages->getEntities()->first()?->getSections()?->getBlocks()->getSlots()->get(self::$firstSlotId)?->getConfig();
        static::assertIsArray($config);
        static::assertSame('overwrittenByCategory', $config['content']['value']);
    }

    public function testCachedLayoutSkipsRepositorySearchAndInvalidatesOnSlotOrPageUpdate(): void
    {
        $pageId = self::$category['cmsPage']['id'];
        $counter = new class {
            public int $loads = 0;
        };

        EventHookDispatcher::fromContainer(static::getContainer())->on(
            CmsPageEvents::PAGE_LOADED_EVENT,
            static function () use ($counter): void {
                ++$counter->loads;
            }
        );

        // First load populates cache.object via cms_page.repository
        $first = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([$pageId]),
            $this->salesChannelContext,
            [
                self::$firstSlotId => [
                    'content' => [
                        'source' => 'static',
                        'value' => 'firstOverride',
                    ],
                ],
            ],
        );

        static::assertSame(1, $counter->loads);
        static::assertSame(
            'firstOverride',
            $first->getEntities()->first()?->getSections()?->getBlocks()->getSlots()->get(self::$firstSlotId)?->getConfig()['content']['value'] ?? null,
        );

        // Second load hits cache without querying cms_page.repository and preserves original default config
        $second = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([$pageId]),
            $this->salesChannelContext,
        );

        static::assertSame(1, $counter->loads);
        static::assertSame(
            'initial',
            $second->getEntities()->first()?->getSections()?->getBlocks()->getSlots()->get(self::$firstSlotId)?->getConfig()['content']['value'] ?? null,
        );

        // Updating a child cms_slot directly invalidates the cached layout
        static::getContainer()->get('cms_slot.repository')->update([
            [
                'id' => self::$firstSlotId,
                'config' => [
                    'content' => [
                        'source' => 'static',
                        'value' => 'updatedInSlot',
                    ],
                ],
            ],
        ], $this->salesChannelContext->getContext());

        $afterSlotUpdate = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([$pageId]),
            $this->salesChannelContext,
        );

        static::assertSame(2, $counter->loads);
        static::assertSame(
            'updatedInSlot',
            $afterSlotUpdate->getEntities()->first()?->getSections()?->getBlocks()->getSlots()->get(self::$firstSlotId)?->getConfig()['content']['value'] ?? null,
        );

        // Updating cms_page directly invalidates the cached layout
        static::getContainer()->get('cms_page.repository')->update([
            [
                'id' => $pageId,
                'name' => 'updated page name',
            ],
        ], $this->salesChannelContext->getContext());

        $afterPageUpdate = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([$pageId]),
            $this->salesChannelContext,
        );

        static::assertSame(3, $counter->loads);
        static::assertSame('updated page name', $afterPageUpdate->getEntities()->first()?->getName());

        // Deleting a child cms_slot directly invalidates the cached layout
        static::getContainer()->get('cms_slot.repository')->delete([
            ['id' => self::$secondSlotId],
        ], $this->salesChannelContext->getContext());

        $afterSlotDelete = $this->salesChannelCmsPageLoader->load(
            new Request(),
            new Criteria([$pageId]),
            $this->salesChannelContext,
        );

        static::assertSame(4, $counter->loads);
        static::assertNull($afterSlotDelete->getEntities()->first()?->getSections()?->getBlocks()->getSlots()->get(self::$secondSlotId));
    }
}
