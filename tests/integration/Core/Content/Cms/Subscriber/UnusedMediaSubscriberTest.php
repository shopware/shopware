<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cms\Subscriber;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Cms\CmsPageCollection;
use Shopware\Core\Content\Cms\Subscriber\UnusedMediaSubscriber;
use Shopware\Core\Content\Media\Event\UnusedMediaSearchEvent;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Test\Category\CategoryBuilder;
use Shopware\Core\Content\Test\Cms\LayoutBuilder;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('discovery')]
class UnusedMediaSubscriberTest extends TestCase
{
    use IntegrationTestBehaviour;

    /**
     * @var EntityRepository<CmsPageCollection>
     */
    private EntityRepository $cmsPageRepository;

    /**
     * @var EntityRepository<MediaCollection>
     */
    private EntityRepository $mediaRepository;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $productRepository;

    /**
     * @var EntityRepository<CategoryCollection>
     */
    private EntityRepository $categoryRepository;

    protected function setUp(): void
    {
        $connection = static::getContainer()->get(Connection::class);

        try {
            $connection->fetchOne('SELECT JSON_OVERLAPS(JSON_ARRAY(1), JSON_ARRAY(1));');
        } catch (\Exception $e) {
            static::markTestSkipped('JSON_OVERLAPS() function not supported on this database');
        }

        parent::setUp();

        $this->cmsPageRepository = static::getContainer()->get('cms_page.repository');
        $this->mediaRepository = static::getContainer()->get('media.repository');
        $this->productRepository = static::getContainer()->get('product.repository');
        $this->categoryRepository = static::getContainer()->get('category.repository');
    }

    public function testMediaIdsAreNotRemovedWhenMediaIsNotReferenced(): void
    {
        $ids = new IdsCollection();
        $media = [];
        foreach (range(1, 10) as $i) {
            $media[] = [
                'id' => $ids->create('media-' . $i),
                'fileName' => "Media $i",
                'fileExtension' => 'jpg',
                'mimeType' => 'image/jpeg',
                'fileSize' => 12345,
            ];
        }
        $this->mediaRepository->create($media, Context::createDefaultContext());

        $mediaIds = array_values($ids->all());

        $event = new UnusedMediaSearchEvent($mediaIds, Context::createDefaultContext());
        $listener = new UnusedMediaSubscriber(static::getContainer()->get(Connection::class));

        $listener->removeUsedMedia($event);

        static::assertSame($mediaIds, $event->getUnusedIds());
    }

    public function testMediaIdsFromAllPossibleLocationsAreRemovedFromEvent(): void
    {
        $mediaIds = $this->createContent();
        $event = new UnusedMediaSearchEvent($mediaIds, Context::createDefaultContext());
        $listener = new UnusedMediaSubscriber(static::getContainer()->get(Connection::class));

        $listener->removeUsedMedia($event);

        static::assertCount(0, $event->getUnusedIds());
    }

    #[DataProvider('elementProvider')]
    public function testMediaOfCmsElementIsUsed(string $type, string $field): void
    {
        $mediaId = $this->createMedia();
        $this->createLayout($type, [$field => ['source' => 'static', 'value' => $mediaId]]);

        $event = new UnusedMediaSearchEvent([$mediaId], Context::createDefaultContext());
        (new UnusedMediaSubscriber(static::getContainer()->get(Connection::class)))->removeUsedMedia($event);

        static::assertSame([], $event->getUnusedIds());
    }

    public function testMediaOfExtensionElementsIsUsed(): void
    {
        $listedMediaId = $this->createMedia();
        $sliderMediaId = $this->createMedia();
        $overrideMediaId = $this->createMedia();
        [$pageId, $slotId] = $this->createLayout('extension-media-list', ['media' => ['source' => 'static', 'value' => [$listedMediaId]]]);
        $this->createLayout('extension-slider', ['sliderItems' => ['source' => 'static', 'value' => [['mediaId' => $sliderMediaId]]]]);

        $this->categoryRepository->create([[
            'name' => 'Category',
            'cmsPageId' => $pageId,
            'slotConfig' => [$slotId => ['media' => ['source' => 'static', 'value' => [$overrideMediaId]]]],
        ]], Context::createDefaultContext());

        $event = new UnusedMediaSearchEvent([$listedMediaId, $sliderMediaId, $overrideMediaId], Context::createDefaultContext());
        (new UnusedMediaSubscriber(static::getContainer()->get(Connection::class)))->removeUsedMedia($event);

        static::assertSame([], $event->getUnusedIds());
    }

    public static function elementProvider(): \Generator
    {
        yield 'video' => ['video', 'media'];
        yield 'preview image of a YouTube video' => ['youtube-video', 'previewMedia'];
        yield 'preview image of a Vimeo video' => ['vimeo-video', 'previewMedia'];
        yield 'manufacturer logo' => ['manufacturer-logo', 'media'];
    }

    #[DataProvider('overrideProvider')]
    public function testMediaOfLayoutOverrideIsUsed(string $type, string $field): void
    {
        $landingPageMediaId = $this->createMedia();
        $homePageMediaId = $this->createMedia();
        [$pageId, $slotId] = $this->createLayout($type, [$field => ['source' => 'static', 'value' => null]]);

        static::getContainer()->get('landing_page.repository')->create([[
            'name' => 'Landing page',
            'url' => 'landing-page',
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
            'cmsPageId' => $pageId,
            'slotConfig' => [$slotId => [$field => ['source' => 'static', 'value' => $landingPageMediaId]]],
        ]], Context::createDefaultContext());

        static::getContainer()->get('sales_channel.repository')->update([[
            'id' => TestDefaults::SALES_CHANNEL,
            'homeCmsPageId' => $pageId,
            'homeSlotConfig' => [$slotId => [$field => ['source' => 'static', 'value' => $homePageMediaId]]],
        ]], Context::createDefaultContext());

        $event = new UnusedMediaSearchEvent([$landingPageMediaId, $homePageMediaId], Context::createDefaultContext());
        (new UnusedMediaSubscriber(static::getContainer()->get(Connection::class)))->removeUsedMedia($event);

        static::assertSame([], $event->getUnusedIds());
    }

    public static function overrideProvider(): \Generator
    {
        yield 'image' => ['image', 'media'];
        yield 'preview image of a YouTube video' => ['youtube-video', 'previewMedia'];
    }

    private function createMedia(): string
    {
        $id = Uuid::randomHex();
        $this->mediaRepository->create([[
            'id' => $id,
            'fileName' => 'media-' . $id,
            'fileExtension' => 'jpg',
            'mimeType' => 'image/jpeg',
            'fileSize' => 12345,
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @param array<string, array{source: string, value: mixed}> $config
     *
     * @return array{string, string} id of the layout and of its slot
     */
    private function createLayout(string $type, array $config): array
    {
        $pageId = Uuid::randomHex();
        $slotId = Uuid::randomHex();
        $this->cmsPageRepository->create([[
            'id' => $pageId,
            'name' => 'Layout',
            'type' => 'landingpage',
            'sections' => [[
                'type' => 'default',
                'position' => 0,
                'blocks' => [[
                    'type' => $type,
                    'position' => 0,
                    'slots' => [['id' => $slotId, 'type' => $type, 'slot' => 'content', 'config' => $config]],
                ]],
            ]],
        ]], Context::createDefaultContext());

        return [$pageId, $slotId];
    }

    /**
     * @return list<string>
     */
    private function createContent(): array
    {
        $ids = new IdsCollection();
        $media = [];
        foreach (range(1, 15) as $i) {
            $media[] = [
                'id' => $ids->create('media-' . $i),
                'fileName' => "Media $i",
                'fileExtension' => 'jpg',
                'mimeType' => 'image/jpeg',
                'fileSize' => 12345,
            ];
        }
        $this->mediaRepository->create($media, Context::createDefaultContext());

        $mediaIds = $ids->all();

        $pages = [];
        $pages[] = (new LayoutBuilder($ids, 'page-1'))
            ->image('media-1')
            ->image('media-2')
            ->build();

        $pages[] = (new LayoutBuilder($ids, 'page-2'))
            ->imageSlider(['media-3', 'media-4'])
            ->imageSlider(['media-4', 'media-5'])
            ->imageGallery(['media-6', 'media-7', 'media-8'])
            ->build();

        // create a product with image slider, and image override
        $product = (new ProductBuilder($ids, 'product-1'))
            ->price(100)
            ->layout('page-2')
            ->slot(
                'slot-1',
                [
                    'sliderItems' => [
                        'source' => 'static',
                        'value' => array_map(static fn (string $id): array => ['mediaId' => $id], array_values($ids->getList(['media-9', 'media-10']))),
                    ],
                    'speed' => ['source' => 'static', 'value' => 300],
                    'autoSlide' => ['source' => 'static', 'value' => false],
                    'minHeight' => ['source' => 'static', 'value' => '300px'],
                    'displayMode' => ['source' => 'static', 'value' => 'standard'],
                    'verticalAlign' => ['source' => 'static', 'value' => null],
                    'navigationDots' => ['source' => 'static', 'value' => true],
                    'autoplayTimeout' => ['source' => 'static', 'value' => 5000],
                    'navigationArrows' => ['source' => 'static', 'value' => 'outside'],
                ],
            )
            ->slot(
                'slot-2',
                [
                    'media' => [
                        'value' => $ids->get('media-11'),
                        'source' => 'static',
                    ],
                    'url' => ['value' => null, 'source' => 'static'],
                    'newTab' => ['value' => false, 'source' => 'static'],
                    'minHeight' => ['source' => 'static', 'value' => '300px'],
                    'displayMode' => ['value' => 'standard', 'source' => 'static'],
                    'verticalAlign' => ['value' => null, 'source' => 'static'],
                ],
            )
            ->slot(
                'slot-3',
                [
                    'media' => [
                        'value' => $ids->get('media-12'),
                        'source' => 'static',
                    ],
                    'url' => ['value' => null, 'source' => 'static'],
                    'newTab' => ['value' => false, 'source' => 'static'],
                    'minHeight' => ['source' => 'static', 'value' => '300px'],
                    'displayMode' => ['value' => 'standard', 'source' => 'static'],
                    'verticalAlign' => ['value' => null, 'source' => 'static'],
                ],
            )
            ->build();

        // create a category with image slider, and image override
        $category = (new CategoryBuilder($ids, 'category-1'))
            ->layout('my-category-layout')
            ->slot(
                'slot-1',
                [
                    'sliderItems' => [
                        'source' => 'static',
                        'value' => array_map(static fn (string $id): array => ['mediaId' => $id], array_values($ids->getList(['media-13', 'media-14']))),
                    ],
                    'speed' => ['source' => 'static', 'value' => 300],
                    'autoSlide' => ['source' => 'static', 'value' => false],
                    'minHeight' => ['source' => 'static', 'value' => '300px'],
                    'displayMode' => ['source' => 'static', 'value' => 'standard'],
                    'verticalAlign' => ['source' => 'static', 'value' => null],
                    'navigationDots' => ['source' => 'static', 'value' => true],
                    'autoplayTimeout' => ['source' => 'static', 'value' => 5000],
                    'navigationArrows' => ['source' => 'static', 'value' => 'outside'],
                ],
            )
            ->slot(
                'slot-2',
                [
                    'media' => [
                        'value' => $ids->get('media-15'),
                        'source' => 'static',
                    ],
                    'url' => ['value' => null, 'source' => 'static'],
                    'newTab' => ['value' => false, 'source' => 'static'],
                    'minHeight' => ['source' => 'static', 'value' => '300px'],
                    'displayMode' => ['value' => 'standard', 'source' => 'static'],
                    'verticalAlign' => ['value' => null, 'source' => 'static'],
                ],
            )
            ->build();

        $this->cmsPageRepository->create($pages, Context::createDefaultContext());
        $this->productRepository->create([$product], Context::createDefaultContext());
        $this->categoryRepository->create([$category], Context::createDefaultContext());

        return array_values($mediaIds);
    }
}
