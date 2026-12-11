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
        $layout = $this->loadLayout((string) $result->layoutId);
        static::assertCount(1, $layout);

        $section = $layout[0];
        static::assertSame('Sw:Grid:Container', $section['component']);
        $block = $section['slots']['content'][0];
        static::assertSame('Sw:Grid:Container', $block['component']);
        static::assertSame([['a1', 'a2']], $block['properties']['gridLayout']['lg']['areas']);

        [$image, $text] = $block['slots']['content'];
        // The image has no media, which the write gate rejects, so it is swapped for a placeholder.
        static::assertSame('Sw:Content:Text', $image['component']);
        static::assertStringContainsString('Migration placeholder', $image['properties']['text'][Defaults::LANGUAGE_SYSTEM]);
        static::assertSame(['Sw:Content:Text', [Defaults::LANGUAGE_SYSTEM => '<p>Hello</p>']], [$text['component'], $text['properties']['text']]);
        static::assertStringContainsString('"Sw:Media:Image" was replaced by a placeholder', implode("\n", $result->notes));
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

        $layout = $this->loadLayout((string) $this->migrator->migrate($pageId, $this->context)->layoutId);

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

        $layout = $this->loadLayout((string) $this->migrator->migrate($pageId, $this->context)->layoutId);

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

        $layout = $this->loadLayout((string) $this->migrator->migrate($pageId, $this->context)->layoutId);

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

        $layout = $this->loadLayout((string) $this->migrator->migrate($pageId, $this->context)->layoutId);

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

        $block = $this->loadLayout((string) $this->migrator->migrate($pageId, $this->context)->layoutId)[0]['slots']['content'][0];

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
        [$sidebar, $main] = $this->loadLayout((string) $result->layoutId)[0]['slots']['content'];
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

        [$sidebar, $main] = $this->loadLayout((string) $this->migrator->migrate($pageId, $this->context)->layoutId)[0]['slots']['content'];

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

        [$sidebar] = $this->loadLayout((string) $this->migrator->migrate($pageId, $this->context)->layoutId)[0]['slots']['content'];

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

        $placeholder = $this->loadLayout((string) $result->layoutId)[0]['slots']['content'][0]['slots']['content'][0];
        static::assertStringContainsString('"acme-unknown"', $placeholder['properties']['text'][Defaults::LANGUAGE_SYSTEM]);
        static::assertSame(['Element "acme-unknown" (slot "content") has no migration mapping and was replaced by a placeholder.'], $result->notes);
    }

    public function testDryRunSavesNothing(): void
    {
        $pageId = $this->createPage('landingpage', [
            $this->section('default', [$this->block('text', ['content' => $this->slot('text', [])])]),
        ]);

        $result = $this->migrator->migrate($pageId, $this->context, dryRun: true);

        static::assertNull($result->layoutId);
        static::assertSame('Sw:Grid:Container', $result->payload[0]['component']);
        static::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM content_layout WHERE name = :name', ['name' => 'Migrated page']));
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

    /**
     * @return list<array<string, mixed>>
     */
    private function loadLayout(string $layoutId): array
    {
        /** @var EntityRepository<ContentLayoutCollection> $repository */
        $repository = static::getContainer()->get('content_layout.repository');
        $layout = $repository->search(new Criteria([$layoutId]), $this->context)->getEntities()->first();
        static::assertNotNull($layout);

        return json_decode((string) json_encode($layout->getLayout()), true, flags: \JSON_THROW_ON_ERROR);
    }
}
