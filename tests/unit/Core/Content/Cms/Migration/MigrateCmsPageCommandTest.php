<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsPageCollection;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Content\Cms\Migration\CmsPageMigrationResult;
use Shopware\Core\Content\Cms\Migration\CmsPageMigrator;
use Shopware\Core\Content\Cms\Migration\MigrateCmsPageCommand;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MigrateCmsPageCommand::class)]
class MigrateCmsPageCommandTest extends TestCase
{
    public function testMigratesTheGivenPage(): void
    {
        $tester = new CommandTester(new MigrateCmsPageCommand($this->migratorExpecting('page-id'), $this->pages([])));

        $tester->execute(['cmsPageId' => 'page-id']);

        static::assertSame(Command::SUCCESS, $tester->getStatusCode());
        static::assertStringContainsString('Saved content layout layout-id', $tester->getDisplay());
    }

    public function testAsksForThePageWhenNoIdIsGiven(): void
    {
        $tester = new CommandTester(new MigrateCmsPageCommand(
            $this->migratorExpecting('product-page-id'),
            $this->pages([$this->page('listing-page-id', 'Listing', 'product_list'), $this->page('product-page-id', 'Product', 'product_detail')]),
        ));
        $tester->setInputs(['2']);

        $tester->execute([]);

        static::assertSame(Command::SUCCESS, $tester->getStatusCode());
        static::assertStringContainsString('[1] Listing (product_list)', $tester->getDisplay());
        static::assertStringContainsString('[2] Product (product_detail)', $tester->getDisplay());
        static::assertStringNotContainsString('Next page', $tester->getDisplay());
    }

    public function testPagesThroughTheChoices(): void
    {
        $firstPage = array_map(fn (int $number) => $this->page('page-' . $number, 'Page ' . $number, 'page'), range(1, 11));
        $tester = new CommandTester(new MigrateCmsPageCommand(
            $this->migratorExpecting('page-11'),
            new StaticEntityRepository([
                new CmsPageCollection($firstPage),
                new CmsPageCollection([$this->page('page-11', 'Page 11', 'page')]),
                new CmsPageCollection($firstPage),
                new CmsPageCollection([$this->page('page-11', 'Page 11', 'page')]),
            ]),
        ));
        $tester->setInputs(['n', 'p', 'n', '11']);

        $tester->execute([]);

        static::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        static::assertStringContainsString('[10] Page 10 (page)', $display);
        static::assertStringNotContainsString('[11] Page 11 (page)' . \PHP_EOL . '  [n ]', $display);
        static::assertStringContainsString('[n ] Next page', $display);
        static::assertStringContainsString('[p ] Previous page', $display);
    }

    public function testRequiresTheIdWhenNotInteractive(): void
    {
        $migrator = $this->createMock(CmsPageMigrator::class);
        $migrator->expects($this->never())->method('migrate');
        $tester = new CommandTester(new MigrateCmsPageCommand($migrator, $this->pages([])));

        $tester->execute([], ['interactive' => false]);

        static::assertSame(Command::INVALID, $tester->getStatusCode());
        static::assertStringContainsString('Provide the id of the CMS page to migrate.', $tester->getDisplay());
    }

    public function testFailsWhenThereAreNoPagesToChooseFrom(): void
    {
        $migrator = $this->createMock(CmsPageMigrator::class);
        $migrator->expects($this->never())->method('migrate');
        $tester = new CommandTester(new MigrateCmsPageCommand($migrator, $this->pages([])));

        $tester->execute([]);

        static::assertSame(Command::FAILURE, $tester->getStatusCode());
        static::assertStringContainsString('There are no CMS pages to migrate.', $tester->getDisplay());
    }

    private function migratorExpecting(string $cmsPageId): CmsPageMigrator
    {
        $migrator = $this->createMock(CmsPageMigrator::class);
        $migrator->expects($this->once())
            ->method('migrate')
            ->with($cmsPageId)
            ->willReturn(new CmsPageMigrationResult('layout-id', 'category', [], []));

        return $migrator;
    }

    /**
     * @param list<CmsPageEntity> $pages
     *
     * @return StaticEntityRepository<CmsPageCollection>
     */
    private function pages(array $pages): StaticEntityRepository
    {
        return new StaticEntityRepository([new CmsPageCollection($pages)]);
    }

    private function page(string $id, string $name, string $type): CmsPageEntity
    {
        $page = new CmsPageEntity();
        $page->setId($id);
        $page->setType($type);
        $page->setTranslated(['name' => $name]);

        return $page;
    }
}
