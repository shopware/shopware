<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cms\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\CmsMigrationLayout;
use Shopware\Core\Content\Cms\Migration\CmsPageMigrator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\AppSystemTestBehaviour;

/**
 * @internal
 */
#[Package('discovery')]
class CmsPageMigratorTest extends TestCase
{
    use AppSystemTestBehaviour;
    use BasicTestDataBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private CmsPageMigrator $migrator;

    private Context $context;

    protected function setUp(): void
    {
        $this->migrator = static::getContainer()->get(CmsPageMigrator::class);
        $this->context = Context::createDefaultContext();
    }

    public function testRebuildsSectionsAndBlocksAsGridContainers(): void
    {
        $pageId = $this->createPage('product_detail', [
            $this->section('default', [
                $this->block('image-text', [
                    'left' => $this->slot('image', ['media' => ['source' => 'static', 'value' => null]]),
                    'right' => $this->slot('text', ['content' => ['source' => 'static', 'value' => '<p>Hello</p>']]),
                ]),
            ]),
        ]);

        $result = $this->migrator->migrate($pageId, $this->context);

        static::assertSame('product', $result->rootSource);
        $layout = $result->layout;
        static::assertCount(1, $layout);

        $section = $layout[0];
        static::assertSame('Sw:Grid:Container', $section['component']);
        $block = $section['slots']['content'][0];
        static::assertSame('Sw:Grid:Container', $block['component']);
        static::assertSame([['a1', 'a2']], $block['properties']['gridLayout']['lg']['areas']);

        [$image, $text] = $block['slots']['content'];
        // The image has no media yet, which only saving requires, so it stays an image for the author to complete.
        static::assertSame('Sw:Media:Image', $image['component']);
        static::assertSame(['Sw:Content:Text', [Defaults::LANGUAGE_SYSTEM => '<p>Hello</p>']], [$text['component'], $text['properties']['text']]);
    }

    public function testTurnsMappedTextIntoAnInlineMappingToken(): void
    {
        $pageId = $this->createPage('product_detail', [
            $this->section('default', [
                $this->block('product-heading', [
                    'left' => $this->slot('product-name', ['content' => ['source' => 'mapped', 'value' => 'product.name']]),
                ]),
            ]),
        ]);

        $layout = $this->migrator->migrate($pageId, $this->context)->layout;

        $text = $layout[0]['slots']['content'][0]['slots']['content'][0];
        static::assertSame([Defaults::LANGUAGE_SYSTEM => '<h1>{{map:product.name}}</h1>'], $text['properties']['text']);
    }

    public function testCarriesEveryLanguageOfATranslatableProperty(): void
    {
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [
                $this->block('text', [
                    'content' => [
                        'type' => 'text',
                        'translations' => [
                            ['languageId' => Defaults::LANGUAGE_SYSTEM, 'config' => ['content' => ['source' => 'static', 'value' => '<p>Hello</p>']]],
                            ['languageId' => $this->getDeDeLanguageId(), 'config' => ['content' => ['source' => 'static', 'value' => '<p>Hallo</p>']]],
                        ],
                    ],
                ]),
            ]),
        ]);

        $layout = $this->migrator->migrate($pageId, $this->context)->layout;

        static::assertEquals(
            [Defaults::LANGUAGE_SYSTEM => '<p>Hello</p>', $this->getDeDeLanguageId() => '<p>Hallo</p>'],
            $layout[0]['slots']['content'][0]['slots']['content'][0]['properties']['text'],
        );
    }

    public function testSplitsOneOldElementIntoSeveralElements(): void
    {
        $pageId = $this->createPage('product_detail', [
            $this->section('default', [
                $this->block('text', ['content' => $this->slot('buy-box', ['product' => ['source' => 'static', 'value' => null]])]),
            ]),
        ]);

        $layout = $this->migrator->migrate($pageId, $this->context)->layout;

        $buyBox = $layout[0]['slots']['content'][0]['slots']['content'][0];
        static::assertSame(
            ['Sw:Product:PriceDisplay', 'Sw:Product:ReviewIndicator', 'Sw:Product:Delivery', 'Sw:Product:VariantSelection', 'Sw:Grid:Container', 'Sw:Content:Text'],
            array_column($buyBox['slots']['content'], 'component'),
        );
    }

    public function testReadsTheMediaIdOfEverySliderItemByItsConfigPath(): void
    {
        $mediaIds = [$this->createMedia(), $this->createMedia()];
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [
                $this->block('image-slider', ['imageSlider' => $this->slot('image-slider', ['sliderItems' => [
                    'source' => 'static',
                    'value' => [['mediaId' => $mediaIds[0], 'url' => null], ['mediaId' => $mediaIds[1], 'url' => null]],
                ]])]),
            ]),
        ]);

        $layout = $this->migrator->migrate($pageId, $this->context)->layout;

        $gallery = $layout[0]['slots']['content'][0]['slots']['content'][0];
        static::assertSame('Sw:Media:Gallery', $gallery['component']);
        static::assertSame($mediaIds, $gallery['properties']['mediaIds']);
    }

    public function testPlacesTheSlotsOfABlockInOneRowLeftToRight(): void
    {
        $text = static fn (string $content): array => ['content' => ['source' => 'static', 'value' => '<p>' . $content . '</p>']];
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [
                $this->block('text-three-column', [
                    'right' => $this->slot('text', $text('right')),
                    'center' => $this->slot('text', $text('center')),
                    'left' => $this->slot('text', $text('left')),
                ]),
            ]),
        ]);

        $block = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0];

        static::assertSame([['a1', 'a2', 'a3']], $block['properties']['gridLayout']['lg']['areas']);
        static::assertSame(
            ['<p>left</p>', '<p>center</p>', '<p>right</p>'],
            array_map(static fn (array $node): string => reset($node['properties']['text']), $block['slots']['content']),
        );
    }

    public function testRebuildsABlockFromTheCorePresetNamedLikeIt(): void
    {
        $text = static fn (string $content): array => ['content' => ['source' => 'static', 'value' => '<p>' . $content . '</p>']];
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [
                $this->block('image-text-row', [
                    'left-image' => $this->slot('image', ['media' => ['source' => 'static', 'value' => null]]),
                    'left-text' => $this->slot('text', $text('left')),
                    'center-image' => $this->slot('image', ['media' => ['source' => 'static', 'value' => null]]),
                    'center-text' => $this->slot('text', $text('center')),
                    'right-image' => $this->slot('image', ['media' => ['source' => 'static', 'value' => null]]),
                ]),
            ]),
        ]);

        $block = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0];

        [$row] = $block['slots']['content'];
        static::assertSame([['a1', 'a2', 'a3']], $row['properties']['gridLayout']['lg']['areas']);
        $columns = array_map(
            static fn (array $column): array => array_map(
                static fn (array $node): string => $node['component'] === 'Sw:Content:Text' ? reset($node['properties']['text']) : $node['component'],
                $column['slots']['content'],
            ),
            $row['slots']['content'],
        );
        static::assertSame('Sw:Media:Image', $columns[0][0]);
        static::assertSame('<p>left</p>', $columns[0][1]);
        static::assertSame('<p>center</p>', $columns[1][1]);
        static::assertSame('Sw:Media:Image', $columns[2][0]);
        // A preset element no slot fills keeps the filler of the old block.
        static::assertStringContainsString('Lorem ipsum', $columns[2][1]);
    }

    public function testKeepsAnEmptiedTextEmptyAndTheFillerOfAnUnsetOne(): void
    {
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [
                $this->block('image-text-row', [
                    'left-image' => $this->slot('image', ['media' => ['source' => 'static', 'value' => null]]),
                    'left-text' => $this->slot('text', ['content' => ['source' => 'static', 'value' => '']]),
                    'center-image' => $this->slot('image', ['media' => ['source' => 'static', 'value' => null]]),
                    'center-text' => $this->slot('text', ['content' => ['source' => 'static', 'value' => null]]),
                ]),
            ]),
        ]);

        $row = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0]['slots']['content'][0];

        [$left, $center] = array_map(static fn (array $column): array => $column['slots']['content'][1]['properties']['text'], $row['slots']['content']);
        static::assertSame([Defaults::LANGUAGE_SYSTEM => ''], $left);
        static::assertStringContainsString('Lorem ipsum', (string) reset($center));
    }

    public function testKeepsTheOwnImagesOfAGalleryInsteadOfThePresetMapping(): void
    {
        $mediaId = $this->createMedia();
        $pageId = $this->createPage('product_detail', [
            $this->section('default', [
                $this->block('gallery-buybox', [
                    'left' => $this->slot('image-gallery', ['sliderItems' => ['source' => 'static', 'value' => [['mediaId' => $mediaId]]]]),
                ]),
            ]),
        ]);

        $row = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0]['slots']['content'][0];

        $gallery = $row['slots']['content'][0];
        static::assertSame('Sw:Media:Gallery', $gallery['component']);
        static::assertSame([$mediaId], $gallery['properties']['mediaIds']);
        static::assertArrayNotHasKey('mediaItems', $gallery['acceptsContext'] ?? []);
    }

    public function testKeepsThePresetMappingOfAGalleryWithoutOwnImages(): void
    {
        $pageId = $this->createPage('product_detail', [
            $this->section('default', [
                $this->block('gallery-buybox', [
                    'left' => $this->slot('image-gallery', ['sliderItems' => ['source' => 'static', 'value' => null]]),
                ]),
            ]),
        ]);

        $row = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0]['slots']['content'][0];

        static::assertSame(['type' => 'root', 'id' => 'product', 'path' => 'media'], $row['slots']['content'][0]['acceptsContext']['mediaItems']['source'] ?? null);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $expected
     */
    #[DataProvider('elementProperties')]
    public function testCarriesTheSettingsOfACoreElement(string $pageType, string $elementType, array $config, string $component, array $expected): void
    {
        $element = $this->migrateElement($pageType, $elementType, $config);

        static::assertSame($component, $element['component']);
        static::assertSame($expected, array_intersect_key($element['properties'] ?? [], $expected));
    }

    public static function elementProperties(): \Generator
    {
        yield 'a Vimeo video' => [
            'landingpage',
            'vimeo-video',
            ['videoID' => ['source' => 'static', 'value' => '76979871'], 'autoplay' => ['source' => 'static', 'value' => true], 'color' => ['source' => 'static', 'value' => '#ff0000']],
            'Sw:Media:Vimeo',
            ['videoId' => '76979871', 'autoplay' => true, 'color' => '#ff0000'],
        ];

        yield 'a YouTube video' => [
            'landingpage',
            'youtube-video',
            ['videoID' => ['source' => 'static', 'value' => 'dQw4w9WgXcQ'], 'autoPlay' => ['source' => 'static', 'value' => true], 'start' => ['source' => 'static', 'value' => 5]],
            'Sw:Media:Youtube',
            ['videoId' => 'dQw4w9WgXcQ', 'autoplay' => true, 'start' => 5],
        ];

        yield 'a product slider with static products' => [
            'landingpage',
            'product-slider',
            ['products' => ['source' => 'static', 'value' => ['0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b']], 'navigationArrows' => ['source' => 'static', 'value' => 'outside']],
            'Sw:Product:Slider',
            ['productIds' => ['0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b'], 'showNavigationArrows' => true],
        ];

        yield 'a manufacturer logo' => [
            'product_detail',
            'manufacturer-logo',
            ['media' => ['source' => 'mapped', 'value' => 'product.manufacturer.media'], 'newTab' => ['source' => 'static', 'value' => true]],
            'Sw:Product:Manufacturer',
            ['newTab' => true],
        ];

        yield 'a video' => [
            'landingpage',
            'video',
            ['media' => ['source' => 'static', 'value' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b'], 'autoPlay' => ['source' => 'static', 'value' => true], 'loop' => ['source' => 'static', 'value' => true], 'showControls' => ['source' => 'static', 'value' => false]],
            'Sw:Media:Video',
            ['mediaId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b', 'autoplay' => true, 'loop' => true, 'showControls' => false],
        ];

        yield 'a product box' => [
            'landingpage',
            'product-box',
            ['product' => ['source' => 'static', 'value' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b'], 'displayMode' => ['source' => 'static', 'value' => 'cover'], 'boxLayout' => ['source' => 'static', 'value' => 'minimal']],
            'Sw:Product:Card',
            ['productId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b', 'showDescription' => false, 'showVariantCharacteristics' => false, 'mediaObjectFit' => 'cover'],
        ];
    }

    public function testKeepsAProductSliderWhoseStreamHasNoEquivalentForTheAuthorToComplete(): void
    {
        $slider = $this->migrateElement('landingpage', 'product-slider', [
            'products' => ['source' => 'product_stream', 'value' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b'],
            'title' => ['source' => 'static', 'value' => 'Bestsellers'],
        ]);

        static::assertSame('Sw:Product:Slider', $slider['component']);
        static::assertArrayNotHasKey('productIds', $slider['properties']);
        static::assertSame([Defaults::LANGUAGE_SYSTEM => 'Bestsellers'], $slider['properties']['title']);
    }

    public function testGivesAMigratedElementTheDefaultBindingOfItsType(): void
    {
        $mediaId = $this->createMedia();

        $image = $this->migrateElement('product_detail', 'image', ['media' => ['source' => 'static', 'value' => $mediaId]]);

        static::assertSame($mediaId, $image['properties']['mediaId']);
        static::assertSame(['entity' => 'media', 'property' => 'mediaId'], $image['dataRequirements']['media']['config']);
    }

    public function testMapsAMappedImageToTheRootSourceOfTheLayout(): void
    {
        $image = $this->migrateElement('product_list', 'image', ['media' => ['source' => 'mapped', 'value' => 'category.media']]);

        static::assertSame('Sw:Media:Image', $image['component']);
        static::assertArrayNotHasKey('mediaId', $image['properties'] ?? []);
        static::assertSame(['type' => 'root', 'id' => 'category', 'path' => 'media'], $image['acceptsContext']['media']['source'] ?? null);
    }

    public function testDropsAMappedSourceTheLayoutDoesNotOffer(): void
    {
        $image = $this->migrateElement('landingpage', 'image', ['media' => ['source' => 'mapped', 'value' => 'category.media']]);

        static::assertSame('Sw:Media:Image', $image['component']);
        static::assertArrayNotHasKey('media', $image['acceptsContext'] ?? []);
        static::assertArrayNotHasKey('mediaId', $image['properties'] ?? []);
    }

    public function testCarriesATextTranslatedOnlyIntoAnotherLanguage(): void
    {
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [
                $this->block('text', [
                    'content' => [
                        'type' => 'text',
                        'translations' => [
                            ['languageId' => $this->getDeDeLanguageId(), 'config' => ['content' => ['source' => 'static', 'value' => '<p>Hallo</p>']]],
                        ],
                    ],
                ]),
            ]),
        ]);

        $text = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0]['slots']['content'][0];

        static::assertSame([$this->getDeDeLanguageId() => '<p>Hallo</p>'], $text['properties']['text']);
    }

    public function testPlacesTheSlotsOfAnAdminExtensionSdkBlockInTheOrderItsAppDeclaredThem(): void
    {
        $block = $this->block('app-renderer', [
            'text-1' => $this->slot('text', ['content' => ['source' => 'static', 'value' => '<p>Teaser</p>']]),
            'text-0' => $this->slot('text', ['content' => ['source' => 'static', 'value' => '<h2>Headline</h2>']]),
        ]);
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [[...$block, 'customFields' => ['appBlockName' => 'text-teaser-section']]]),
        ]);

        $block = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0];

        // An app block named like a core block is not rebuilt from the core block's preset.
        static::assertSame([['a1', 'a2']], $block['properties']['gridLayout']['lg']['areas']);
        static::assertSame(
            ['<h2>Headline</h2>', '<p>Teaser</p>'],
            array_map(static fn (array $node): string => reset($node['properties']['text']), $block['slots']['content']),
        );
    }

    public function testMigratesADuplicateSlotOnceAsTheStorefrontRendersIt(): void
    {
        $block = $this->block('text', []);
        $block['slots'] = [
            ['slot' => 'content', 'type' => 'text', 'config' => ['content' => ['source' => 'static', 'value' => '<p>Once</p>']]],
            ['slot' => 'content', 'type' => 'text', 'config' => ['content' => ['source' => 'static', 'value' => '<p>Once</p>']]],
        ];
        $pageId = $this->createPage('landingpage', [$this->section('default', [$block])]);

        $migrated = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0];

        static::assertCount(1, $migrated['slots']['content']);
        static::assertSame('Sw:Content:Text', $migrated['slots']['content'][0]['component']);
    }

    public function testSplitsASidebarSectionIntoTwoColumns(): void
    {
        $pageId = $this->createPage('product_list', [
            $this->section('sidebar', [
                $this->block('sidebar-filter', ['content' => $this->slot('sidebar-filter', [])], 'sidebar'),
                $this->block('product-listing', ['content' => $this->slot('product-listing', [])], 'main'),
            ]),
        ]);

        $result = $this->migrator->migrate($pageId, $this->context);

        static::assertSame('category', $result->rootSource);
        $section = $result->layout[0];
        static::assertSame('start', $section['properties']['align']);
        static::assertSame(CmsMigrationLayout::SIDEBAR_SECTION_PROPERTIES['gridLayout'], $section['properties']['gridLayout']);
        [$sidebar, $main] = $section['slots']['content'];
        static::assertSame('Sw:Filter:Panel', $sidebar['slots']['content'][0]['slots']['content'][0]['component']);
        static::assertSame('Sw:Product:Listing', $main['slots']['content'][0]['slots']['content'][0]['component']);
    }

    public function testLaysOutTheFilterPanelByTheSectionPositionOfItsBlock(): void
    {
        $pageId = $this->createPage('product_list', [
            $this->section('sidebar', [
                $this->block('sidebar-filter', ['content' => $this->slot('sidebar-filter', [])], 'sidebar'),
                $this->block('sidebar-filter', ['content' => $this->slot('sidebar-filter', [])], 'main'),
            ]),
        ]);

        [$sidebar, $main] = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'];

        static::assertSame('vertical', $sidebar['slots']['content'][0]['slots']['content'][0]['properties']['displayType']);
        static::assertSame('inline', $main['slots']['content'][0]['slots']['content'][0]['properties']['displayType']);
    }

    public function testHidesASidebarOnMobileOnly(): void
    {
        $pageId = $this->createPage('product_list', [
            $this->section('sidebar', [
                $this->block('sidebar-filter', ['content' => $this->slot('sidebar-filter', [])], 'sidebar'),
            ], ['mobileBehavior' => 'hidden']),
        ]);

        [$sidebar] = $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'];

        static::assertEquals(
            ['xs' => false, 'sm' => false, 'md' => true, 'lg' => true, 'xl' => true, 'xxl' => true],
            $sidebar['style']['display'],
        );
    }

    public function testMigratesAnElementWithTheMappingAnInstalledAppStored(): void
    {
        $this->loadAppsFromDir(__DIR__ . '/_fixtures/block-templates/Apps');

        $quote = $this->migrateElement('landingpage', 'acme-quote', ['quote' => ['source' => 'static', 'value' => '<p>Quote</p>']]);

        static::assertSame('Sw:Content:Text', $quote['component']);
        static::assertSame([Defaults::LANGUAGE_SYSTEM => '<p>Quote</p>'], $quote['properties']['text']);
    }

    public function testFailsForAnElementWithoutMapping(): void
    {
        $this->expectExceptionObject(CmsException::migrationElementNotMapped('acme-unknown'));

        $this->migrateElement('landingpage', 'acme-unknown', ['title' => ['source' => 'static', 'value' => 'Teaser']]);
    }

    public function testSuggestsTheNameOfThePageAndSavesNothing(): void
    {
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [$this->block('text', ['content' => $this->slot('text', [])])]),
        ]);
        $layoutCount = static fn (): int => (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM content_layout');
        $before = $layoutCount();

        $result = $this->migrator->migrate($pageId, $this->context);

        static::assertSame('Migrated page', $result->name);
        static::assertSame('landing_page', $result->rootSource);
        static::assertSame($before, $layoutCount());
    }

    #[DataProvider('takenNames')]
    public function testCountsTheNameUpWhenALayoutAlreadyUsesIt(string $takenName): void
    {
        $pageId = $this->createPage('landingpage', []);
        static::getContainer()->get(Connection::class)->insert('content_layout', [
            'id' => Uuid::randomBytes(),
            'name' => $takenName,
            'version' => '1.0.0',
            'root_source' => 'landing_page',
            'layout' => '[]',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        static::assertSame('Migrated page (2)', $this->migrator->migrate($pageId, $this->context)->name);
    }

    public static function takenNames(): \Generator
    {
        yield 'the same name' => ['Migrated page'];
        yield 'the name in other case, which the unique index treats as the same' => ['MIGRATED PAGE'];
        yield 'the name with an accent, which the unique index treats as the same' => ['Mìgrated page'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function defaultPageProvider(): iterable
    {
        yield 'Default listing layout' => ['Default listing layout'];
        yield 'Default listing layout with sidebar' => ['Default listing layout with sidebar'];
        yield 'Default product page Layout' => ['Default product page Layout'];
        // @TODO: the element "form" has no mapping yet, which prevents migrating this page
        // yield 'Default shop page layout with contact form' => ['Default shop page layout with contact form'];
        // @TODO: the element "form" has no mapping yet, which prevents migrating this page
        // yield 'Default shop page layout with newsletter form' => ['Default shop page layout with newsletter form'];
        // @TODO: the element "form" has no mapping yet, which prevents migrating this page
        // yield 'Default shop page layout with revocation request form' => ['Default shop page layout with revocation request form'];
        yield 'Payment / Shipping' => ['Payment / Shipping'];
        yield 'Terms of service' => ['Terms of service'];
        yield 'Right of rescission' => ['Right of rescission'];
        yield 'Privacy' => ['Privacy'];
        yield 'Imprint' => ['Imprint'];
    }

    /**
     * Every CMS page Shopware ships can be migrated; a page that cannot yet is listed in the provider with what it lacks.
     */
    #[DataProvider('defaultPageProvider')]
    public function testMigratesADefaultPage(string $name): void
    {
        $pageId = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(cms_page_id)) FROM cms_page_translation WHERE name = :name AND language_id = :languageId',
            ['name' => $name, 'languageId' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
        );
        static::assertIsString($pageId, \sprintf('The default page "%s" does not exist.', $name));

        $result = $this->migrator->migrate($pageId, $this->context);

        static::assertNotSame([], $result->layout);
    }

    public function testThrowsForAMissingPage(): void
    {
        $pageId = Uuid::randomHex();

        $this->expectExceptionObject(CmsException::pageNotFound($pageId));

        $this->migrator->migrate($pageId, $this->context);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed> the element the old element of a one-slot block became
     */
    private function migrateElement(string $pageType, string $elementType, array $config): array
    {
        $pageId = $this->createPage($pageType, [$this->section('default', [$this->block('text', ['content' => $this->slot($elementType, $config)])])]);

        return $this->migrator->migrate($pageId, $this->context)->layout[0]['slots']['content'][0]['slots']['content'][0];
    }

    /**
     * @param list<array<string, mixed>> $sections
     */
    private function createPage(string $type, array $sections): string
    {
        $id = Uuid::randomHex();
        static::getContainer()->get('cms_page.repository')->create([[
            'id' => $id,
            'type' => $type,
            'name' => 'Migrated page',
            'sections' => $sections,
        ]], $this->context);

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array<string, mixed> $fields further section fields, such as `mobileBehavior`
     *
     * @return array<string, mixed>
     */
    private function section(string $type, array $blocks, array $fields = []): array
    {
        return ['type' => $type, 'position' => 0, 'blocks' => $blocks, ...$fields];
    }

    /**
     * @param array<string, array<string, mixed>> $slots keyed by slot name
     *
     * @return array<string, mixed>
     */
    private function block(string $type, array $slots, string $sectionPosition = 'main'): array
    {
        static $position = 0;

        $blockSlots = [];
        foreach ($slots as $name => $slot) {
            $blockSlots[] = ['slot' => $name, ...$slot];
        }

        return ['type' => $type, 'position' => ++$position, 'sectionPosition' => $sectionPosition, 'slots' => $blockSlots];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function slot(string $type, array $config): array
    {
        return ['type' => $type, 'config' => $config];
    }

    private function createMedia(): string
    {
        $id = Uuid::randomHex();
        static::getContainer()->get('media.repository')->create([['id' => $id]], $this->context);

        return $id;
    }
}
