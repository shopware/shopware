<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cms\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\CmsPageMigrator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('discovery')]
class CmsPageMigratorTest extends TestCase
{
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
                $this->block('image-text-row', [
                    'right-text' => $this->slot('text', $text('right')),
                    'center-text' => $this->slot('text', $text('center')),
                    'left-text' => $this->slot('text', $text('left')),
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
        [$sidebar, $main] = $result->layout[0]['slots']['content'];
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

    public function testReplacesAnElementWithoutMappingByAPlaceholder(): void
    {
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [$this->block('text', ['content' => $this->slot('acme-unknown', [])])]),
        ]);

        $result = $this->migrator->migrate($pageId, $this->context);

        $placeholder = $result->layout[0]['slots']['content'][0]['slots']['content'][0];
        static::assertStringContainsString('"acme-unknown"', $placeholder['properties']['text'][Defaults::LANGUAGE_SYSTEM]);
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

    public function testCountsTheNameUpWhenALayoutAlreadyUsesIt(): void
    {
        $pageId = $this->createPage('landingpage', []);
        static::getContainer()->get(Connection::class)->insert('content_layout', [
            'id' => Uuid::randomBytes(),
            'name' => 'Migrated page',
            'version' => '1.0.0',
            'root_source' => 'landing_page',
            'layout' => '[]',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        static::assertSame('Migrated page (2)', $this->migrator->migrate($pageId, $this->context)->name);
    }

    public function testThrowsForAMissingPage(): void
    {
        $pageId = Uuid::randomHex();

        $this->expectExceptionObject(CmsException::pageNotFound($pageId));

        $this->migrator->migrate($pageId, $this->context);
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
