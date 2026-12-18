<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutCreator;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidForeignKeyReferenceException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('framework')]
class LayoutCreatorTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    /**
     * The tables that the create of a page writes to.
     */
    private const PAGE_TABLES = ['content_layout', 'content_layout_revision', 'landing_page', 'landing_page_content_layout'];

    private LayoutCreator $creator;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->creator = static::getContainer()->get(LayoutCreator::class);
        $this->connection = static::getContainer()->get(Connection::class);
    }

    #[Group('spec:ES-MANAGE-004')]
    #[TestDox('creates a template as a layout with one empty root that is its live revision')]
    public function testCreatesATemplate(): void
    {
        $rowCounts = $this->countRows(['landing_page']);

        $layoutId = $this->creator->createTemplate('Sale category', 'category', Context::createDefaultContext());

        $layout = $this->connection->fetchAssociative(
            'SELECT `name`, `version`, `root_source`, `layout` FROM `content_layout` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($layoutId)],
        );
        static::assertIsArray($layout);
        static::assertSame(['Sale category', '1.0.0', 'category'], [$layout['name'], $layout['version'], $layout['root_source']]);
        static::assertSame([LayoutCreator::ROOT_COMPONENT], array_column(json_decode($layout['layout'], true, 512, \JSON_THROW_ON_ERROR), 'component'));
        static::assertNotSame('', static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($layoutId));
        static::assertSame($rowCounts, $this->countRows(['landing_page']));
    }

    #[Group('spec:ES-MANAGE-043')]
    #[TestDox('creates a page with an inactive landing page that has its name and URL in the system language, and assigns the page to it for all sales channels')]
    public function testCreatesAPageWithItsInactiveLandingPage(): void
    {
        $created = $this->creator->createPage('Winter sale', 'winter-sale', [TestDefaults::SALES_CHANNEL], Context::createDefaultContext());

        static::assertSame(
            ['name' => 'Winter sale', 'root_source' => 'landing_page'],
            $this->connection->fetchAssociative('SELECT `name`, `root_source` FROM `content_layout` WHERE `id` = :id', ['id' => Uuid::fromHexToBytes($created['id'])]),
        );
        static::assertSame(
            [['active' => '0', 'name' => 'Winter sale', 'url' => 'winter-sale', 'language' => Defaults::LANGUAGE_SYSTEM]],
            $this->connection->fetchAllAssociative(
                <<<'SQL'
                    SELECT `landing_page`.`active`, `translation`.`name`, `translation`.`url`, LOWER(HEX(`translation`.`language_id`)) AS `language`
                    FROM `landing_page`
                    INNER JOIN `landing_page_translation` `translation` ON `translation`.`landing_page_id` = `landing_page`.`id`
                    WHERE `landing_page`.`id` = :id
                    SQL,
                ['id' => Uuid::fromHexToBytes($created['landingPageId'])],
            ),
        );
        static::assertSame(
            [TestDefaults::SALES_CHANNEL],
            $this->connection->fetchFirstColumn('SELECT LOWER(HEX(`sales_channel_id`)) FROM `landing_page_sales_channel` WHERE `landing_page_id` = :id', ['id' => Uuid::fromHexToBytes($created['landingPageId'])]),
        );
        static::assertSame(
            [['layout' => $created['id'], 'sales_channel_id' => null]],
            $this->connection->fetchAllAssociative(
                'SELECT LOWER(HEX(`content_layout_id`)) AS `layout`, `sales_channel_id` FROM `landing_page_content_layout` WHERE `landing_page_id` = :id',
                ['id' => Uuid::fromHexToBytes($created['landingPageId'])],
            ),
        );
    }

    #[TestDox('creates neither the layout nor the landing page of a page when its sales channel does not exist')]
    public function testPageIsAllOrNothing(): void
    {
        $rowCounts = $this->countRows(self::PAGE_TABLES);

        try {
            $this->creator->createPage('Winter sale', 'winter-sale', [TestDefaults::SALES_CHANNEL, Uuid::randomHex()], Context::createDefaultContext());
            static::fail('The page was created for a sales channel that does not exist.');
        } catch (InvalidForeignKeyReferenceException) {
        }

        static::assertSame($rowCounts, $this->countRows(self::PAGE_TABLES));
    }

    #[TestDox('names every privilege a page needs and the caller lacks, before it writes anything')]
    public function testPageNamesTheMissingPrivileges(): void
    {
        $context = LayoutOverviewFixtures::createRestrictedContext(['landing_page:create', 'landing_page_sales_channel:create']);
        $rowCounts = $this->countRows(self::PAGE_TABLES);

        try {
            $this->creator->createPage('Winter sale', 'winter-sale', [TestDefaults::SALES_CHANNEL], $context);
            static::fail('The page was created without the privileges it needs.');
        } catch (MissingPrivilegeException $exception) {
            static::assertSame(['content_layout:create', 'landing_page_content_layout:create'], json_decode($exception->getMessage(), true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
        }

        static::assertSame($rowCounts, $this->countRows(self::PAGE_TABLES));
    }

    #[Group('spec:ES-MANAGE-051')]
    #[TestDox('creates a page with its inactive landing page without the privileges for landing pages, which still allow no other landing page')]
    public function testPageNeedsNoPrivilegeForLandingPages(): void
    {
        $context = LayoutOverviewFixtures::createRestrictedContext(['content_layout:create', 'landing_page_content_layout:create']);

        $created = $this->creator->createPage('Winter sale', 'winter-sale', [TestDefaults::SALES_CHANNEL], $context);

        static::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT `active` FROM `landing_page` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($created['landingPageId'])],
        ));

        $this->expectException(MissingPrivilegeException::class);

        static::getContainer()->get('landing_page.repository')->create([[
            'name' => 'Black Friday',
            'url' => 'black-friday',
            'active' => true,
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
        ]], $context);
    }

    #[Group('spec:ES-MANAGE-033')]
    #[TestDox('creates no template with the name of a layout, regardless of case')]
    public function testTemplateWithTheNameOfALayoutIsRejected(): void
    {
        $this->creator->createTemplate('Winter sale', 'category', Context::createDefaultContext());
        $rowCounts = $this->countRows(['content_layout']);

        try {
            $this->creator->createTemplate('winter SALE', 'product', Context::createDefaultContext());
            static::fail('A second layout was created with the name of an existing one.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_NAME_NOT_UNIQUE, $exception->getErrorCode());
        }

        static::assertSame($rowCounts, $this->countRows(['content_layout']));
    }

    #[TestDox('answers that the name is taken when a different request creates a layout with it right before the write')]
    public function testTemplateWhoseNameIsTakenBeforeTheWriteIsRejected(): void
    {
        $container = static::getContainer();
        $racingRevisionService = static::createStub(LayoutRevisionService::class);
        $racingRevisionService->method('write')->willReturnCallback($this->writeAfterADifferentRequestTookTheName(...));
        $racingCreator = new LayoutCreator(
            $container->get(Connection::class),
            $racingRevisionService,
            $container->get('landing_page.repository'),
            $container->get('landing_page_content_layout.repository'),
            $container->get(ClockInterface::class),
        );
        $rowCounts = $this->countRows(['content_layout']);

        try {
            $racingCreator->createTemplate('Winter sale', 'product', Context::createDefaultContext());
            static::fail('The create did not answer that the name is taken.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_NAME_NOT_UNIQUE, $exception->getErrorCode());
        }

        static::assertSame($rowCounts['content_layout'] + 1, $this->countRows(['content_layout'])['content_layout']);
    }

    #[Group('spec:ES-MANAGE-033')]
    #[TestDox('creates neither a page nor its landing page with the name of a layout')]
    public function testPageWithTheNameOfALayoutIsRejected(): void
    {
        $this->creator->createTemplate('Winter sale', 'category', Context::createDefaultContext());
        $rowCounts = $this->countRows(self::PAGE_TABLES);

        try {
            $this->creator->createPage('Winter sale', 'winter-sale', [TestDefaults::SALES_CHANNEL], Context::createDefaultContext());
            static::fail('A page was created with the name of an existing layout.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_NAME_NOT_UNIQUE, $exception->getErrorCode());
        }

        static::assertSame($rowCounts, $this->countRows(self::PAGE_TABLES));
    }

    #[Group('spec:ES-MANAGE-047')]
    #[TestDox('creates no page whose name is the name of a layout between spaces')]
    public function testPageWithTheNameOfALayoutBetweenSpacesIsRejected(): void
    {
        $this->creator->createPage('Summer sale', 'summer-sale', [TestDefaults::SALES_CHANNEL], Context::createDefaultContext());
        $rowCounts = $this->countRows(self::PAGE_TABLES);

        try {
            $this->creator->createPage(' Summer sale ', 'summer-sale-2', [TestDefaults::SALES_CHANNEL], Context::createDefaultContext());
            static::fail('A page was created with the name of an existing layout between spaces.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_NAME_NOT_UNIQUE, $exception->getErrorCode());
        }

        static::assertSame($rowCounts, $this->countRows(self::PAGE_TABLES));
    }

    #[Group('spec:ES-MANAGE-047')]
    #[TestDox('stores the name of a page and the URL of its landing page without the spaces around them')]
    public function testPageIsStoredWithoutTheSpacesAroundItsNameAndUrl(): void
    {
        $created = $this->creator->createPage(' Autumn sale ', ' autumn-sale ', [TestDefaults::SALES_CHANNEL], Context::createDefaultContext());

        static::assertSame('Autumn sale', $this->connection->fetchOne('SELECT `name` FROM `content_layout` WHERE `id` = :id', ['id' => Uuid::fromHexToBytes($created['id'])]));
        static::assertSame(
            [['name' => 'Autumn sale', 'url' => 'autumn-sale']],
            $this->connection->fetchAllAssociative(
                'SELECT `name`, `url` FROM `landing_page_translation` WHERE `landing_page_id` = :id',
                ['id' => Uuid::fromHexToBytes($created['landingPageId'])],
            ),
        );
    }

    #[TestDox('stores the name of a template without the spaces around it')]
    public function testTemplateIsStoredWithoutTheSpacesAroundItsName(): void
    {
        $layoutId = $this->creator->createTemplate("\t Sale category ", 'category', Context::createDefaultContext());

        static::assertSame('Sale category', $this->connection->fetchOne('SELECT `name` FROM `content_layout` WHERE `id` = :id', ['id' => Uuid::fromHexToBytes($layoutId)]));
    }

    /**
     * @param list<array{id: string, expectedHeadRevisionId: string|null, layout: StoredTree, fields: array<string, mixed>}> $rows
     *
     * @return array<string, string>
     */
    private function writeAfterADifferentRequestTookTheName(array $rows, Context $context): array
    {
        $this->creator->createTemplate('Winter sale', 'category', $context);

        return static::getContainer()->get(LayoutRevisionService::class)->write($rows, $context);
    }

    /**
     * @param list<string> $tables
     *
     * @return array<string, int> the number of rows of each table
     */
    private function countRows(array $tables): array
    {
        return array_combine($tables, array_map(fn (string $table): int => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '`'), $tables));
    }
}
