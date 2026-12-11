<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutCreator;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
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

    private LayoutCreator $creator;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->creator = static::getContainer()->get(LayoutCreator::class);
        $this->connection = static::getContainer()->get(Connection::class);
    }

    #[TestDox('creates a template as a layout with one empty root that is its live revision')]
    public function testCreatesATemplate(): void
    {
        $layoutId = $this->creator->createTemplate('Sale category', 'category', Context::createDefaultContext());

        $layout = $this->connection->fetchAssociative(
            'SELECT `name`, `version`, `root_source`, `layout` FROM `content_layout` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($layoutId)],
        );
        static::assertIsArray($layout);
        static::assertSame(['Sale category', '1.0.0', 'category'], [$layout['name'], $layout['version'], $layout['root_source']]);
        static::assertSame([LayoutCreator::ROOT_COMPONENT], array_column(json_decode($layout['layout'], true, 512, \JSON_THROW_ON_ERROR), 'component'));
        static::assertNotSame('', static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($layoutId));
        static::assertSame(0, $this->countRows('landing_page'));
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
        try {
            $this->creator->createPage('Winter sale', 'winter-sale', [TestDefaults::SALES_CHANNEL, Uuid::randomHex()], Context::createDefaultContext());
            static::fail('The page was created for a sales channel that does not exist.');
        } catch (InvalidForeignKeyReferenceException) {
        }

        static::assertSame(0, $this->countRows('content_layout'));
        static::assertSame(0, $this->countRows('content_layout_revision'));
        static::assertSame(0, $this->countRows('landing_page'));
        static::assertSame(0, $this->countRows('landing_page_content_layout'));
    }

    #[TestDox('names every privilege a page needs and the caller lacks, before it writes anything')]
    public function testPageNamesTheMissingPrivileges(): void
    {
        $source = new AdminApiSource(null);
        $source->setPermissions(['content_layout:create', 'landing_page:create']);

        try {
            $this->creator->createPage('Winter sale', 'winter-sale', [TestDefaults::SALES_CHANNEL], Context::createDefaultContext($source));
            static::fail('The page was created without the privileges it needs.');
        } catch (MissingPrivilegeException $exception) {
            static::assertSame(['landing_page_sales_channel:create', 'landing_page_content_layout:create'], json_decode($exception->getMessage(), true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
        }

        static::assertSame(0, $this->countRows('content_layout'));
        static::assertSame(0, $this->countRows('landing_page'));
    }

    private function countRows(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '`');
    }
}
