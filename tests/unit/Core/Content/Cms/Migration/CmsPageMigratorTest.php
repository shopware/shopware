<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\CmsPageCollection;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Content\Cms\Migration\CmsLayoutStructureConverter;
use Shopware\Core\Content\Cms\Migration\CmsMigrationNode;
use Shopware\Core\Content\Cms\Migration\CmsPageMigrator;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationResult;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsPageMigrator::class)]
class CmsPageMigratorTest extends TestCase
{
    public function testAttachesEveryMigratedSectionAsANewScaffold(): void
    {
        $page = $this->page('product_detail', 'Product page', ['first', 'second']);

        $structure = $this->createMock(CmsLayoutStructureConverter::class);
        $structure->expects($this->exactly(2))
            ->method('convertSection')
            ->willReturnCallback(static fn (CmsSectionEntity $section, string $rootSource): CmsMigrationNode => new CmsMigrationNode('Sw:Grid:Container', id: $section->getId() . '-' . $rootSource));

        $decoder = $this->createMock(DraftLayoutDecoder::class);
        $decoder->expects($this->once())
            ->method('decode')
            ->with([['id' => 'first-product', 'component' => 'Sw:Grid:Container'], ['id' => 'second-product', 'component' => 'Sw:Grid:Container']])
            ->willReturn([]);

        $pipeline = $this->createMock(MutationPipeline::class);
        $pipeline->expects($this->once())
            ->method('run')
            ->willReturnCallback(static function (mixed $mutation, StoredTree $tree): MutationResult {
                static::assertSame('product', $tree->rootSource);

                return MutationResult::fromParts(new StoredTree([new StoredElement('stored', 'Sw:Grid:Container')]), [], new DiagnosticsReport([]), []);
            });

        $result = $this->migrator([$page], $structure, $decoder, $pipeline)->migrate($page->getId(), Context::createDefaultContext());

        static::assertSame('Product page', $result->name);
        static::assertSame('product', $result->rootSource);
        static::assertSame('stored', $result->layout[0]['id']);
        static::assertSame('Sw:Grid:Container', $result->layout[0]['component']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rootSourceProvider(): iterable
    {
        yield 'product detail page' => ['product_detail', 'product'];
        yield 'listing page' => ['product_list', 'category'];
        yield 'shop page' => ['page', 'category'];
        yield 'landing page' => ['landingpage', 'landing_page'];
        yield 'unknown page type' => ['acme_page', 'none'];
    }

    #[DataProvider('rootSourceProvider')]
    public function testPicksTheRootSourceByPageType(string $pageType, string $rootSource): void
    {
        $page = $this->page($pageType, 'Page', []);

        $result = $this->migrator([$page])->migrate($page->getId(), Context::createDefaultContext());

        static::assertSame($rootSource, $result->rootSource);
    }

    public function testCountsTheNameUpWhileLayoutsUseIt(): void
    {
        $page = $this->page('page', 'Listing', []);
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql, array $parameters): string|false => \in_array($parameters['name'], ['Listing', 'Listing (2)'], true) ? '1' : false,
        );

        $result = $this->migrator([$page], connection: $connection)->migrate($page->getId(), Context::createDefaultContext());

        static::assertSame('Listing (3)', $result->name);
    }

    public function testShortensALongNameForTheCounter(): void
    {
        $name = str_repeat('a', 255);
        $page = $this->page('page', $name, []);
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql, array $parameters): string|false => $parameters['name'] === $name ? '1' : false,
        );

        $result = $this->migrator([$page], connection: $connection)->migrate($page->getId(), Context::createDefaultContext());

        static::assertSame(str_repeat('a', 251) . ' (2)', $result->name);
    }

    public function testFallsBackToThePageIdForAPageWithoutName(): void
    {
        $page = $this->page('page', null, []);

        $result = $this->migrator([$page])->migrate($page->getId(), Context::createDefaultContext());

        static::assertSame($page->getId(), $result->name);
    }

    public function testFailsForAMissingPage(): void
    {
        $pageId = Uuid::randomHex();

        $this->expectExceptionObject(CmsException::pageNotFound($pageId));

        $this->migrator([])->migrate($pageId, Context::createDefaultContext());
    }

    /**
     * @param list<CmsPageEntity> $pages
     */
    private function migrator(
        array $pages,
        ?CmsLayoutStructureConverter $structure = null,
        ?DraftLayoutDecoder $decoder = null,
        ?MutationPipeline $pipeline = null,
        ?Connection $connection = null,
    ): CmsPageMigrator {
        if ($pipeline === null) {
            $pipeline = static::createStub(MutationPipeline::class);
            $pipeline->method('run')->willReturn(MutationResult::fromParts(new StoredTree([]), [], new DiagnosticsReport([]), []));
        }

        $types = static::createStub(AbstractContentSystemElementTypeRegistry::class);

        if ($connection === null) {
            $connection = static::createStub(Connection::class);
            $connection->method('fetchOne')->willReturn(false);
        }

        return new CmsPageMigrator(
            new StaticEntityRepository([new CmsPageCollection($pages)]),
            $structure ?? static::createStub(CmsLayoutStructureConverter::class),
            $decoder ?? static::createStub(DraftLayoutDecoder::class),
            $pipeline,
            $types,
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $types),
            static::createStub(RootSourceRegistry::class),
            new StoredTreeCodec(new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class))),
            $connection,
        );
    }

    /**
     * @param list<string> $sectionIds
     */
    private function page(string $type, ?string $name, array $sectionIds): CmsPageEntity
    {
        $sections = new CmsSectionCollection();
        foreach ($sectionIds as $sectionId) {
            $section = new CmsSectionEntity();
            $section->setId($sectionId);
            $sections->add($section);
        }

        $page = new CmsPageEntity();
        $page->setId(Uuid::randomHex());
        $page->setType($type);
        $page->setName($name);
        $page->setSections($sections);

        return $page;
    }
}
