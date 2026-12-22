<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\Column;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797575200ContentLayoutLandingPage;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797575200ContentLayoutLandingPage::class)]
class Migration1797575200ContentLayoutLandingPageTest extends TestCase
{
    private Connection $connection;

    private string $layoutId;

    private string $landingPageId;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->connection->executeStatement('DROP TABLE IF EXISTS `content_layout_landing_page`');

        $this->layoutId = Uuid::randomBytes();
        $this->landingPageId = Uuid::randomBytes();
        $createdAt = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->connection->insert('content_layout', [
            'id' => $this->layoutId,
            'name' => 'Landing page migration test ' . Uuid::fromBytesToHex($this->layoutId),
            'version' => '1.0.0',
            'layout' => '[]',
            'root_source' => 'landing_page',
            'created_at' => $createdAt,
        ]);
        $this->connection->insert('landing_page', [
            'id' => $this->landingPageId,
            'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'active' => 0,
            'created_at' => $createdAt,
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->delete('landing_page', ['id' => $this->landingPageId]);
        $this->connection->delete('content_layout', ['id' => $this->layoutId]);
        (new Migration1797575200ContentLayoutLandingPage())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797575200, (new Migration1797575200ContentLayoutLandingPage())->getCreationTimestamp());
    }

    public function testUpdateCreatesTheTableOnEveryRun(): void
    {
        $migration = new Migration1797575200ContentLayoutLandingPage();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(
            ['content_layout_id', 'landing_page_id', 'landing_page_version_id', 'created_at'],
            array_map(static fn (Column $column): string => $column->name, TableHelper::getTable($this->connection, 'content_layout_landing_page')->columns),
        );
    }

    public function testDeleteOfThePageRemovesTheRow(): void
    {
        (new Migration1797575200ContentLayoutLandingPage())->update($this->connection);
        $this->insertRow();

        $this->connection->delete('content_layout', ['id' => $this->layoutId]);

        static::assertSame(0, $this->countRows());
    }

    public function testDeleteOfTheLandingPageRemovesTheRow(): void
    {
        (new Migration1797575200ContentLayoutLandingPage())->update($this->connection);
        $this->insertRow();

        $this->connection->delete('landing_page', ['id' => $this->landingPageId]);

        static::assertSame(0, $this->countRows());
    }

    private function insertRow(): void
    {
        $this->connection->insert('content_layout_landing_page', [
            'content_layout_id' => $this->layoutId,
            'landing_page_id' => $this->landingPageId,
            'landing_page_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function countRows(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `content_layout_landing_page` WHERE `content_layout_id` = ? OR `landing_page_id` = ?',
            [$this->layoutId, $this->landingPageId],
        );
    }
}
