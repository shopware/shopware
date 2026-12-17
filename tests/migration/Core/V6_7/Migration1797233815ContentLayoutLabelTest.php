<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\Column;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797233815ContentLayoutLabel;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797233815ContentLayoutLabel::class)]
class Migration1797233815ContentLayoutLabelTest extends TestCase
{
    private Connection $connection;

    private string $layoutId;

    private string $labelId;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->connection->executeStatement('DROP TABLE IF EXISTS `content_layout_label_mapping`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `content_layout_label`');

        $this->layoutId = Uuid::randomBytes();
        $this->labelId = Uuid::randomBytes();
        $this->connection->insert('content_layout', [
            'id' => $this->layoutId,
            'name' => 'Label migration test ' . Uuid::fromBytesToHex($this->layoutId),
            'version' => '1.0.0',
            'layout' => '[]',
            'root_source' => 'none',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->delete('content_layout', ['id' => $this->layoutId]);
        (new Migration1797233815ContentLayoutLabel())->update($this->connection);
        $this->connection->delete('content_layout_label', ['id' => $this->labelId]);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797233815, (new Migration1797233815ContentLayoutLabel())->getCreationTimestamp());
    }

    public function testUpdateCreatesTheTablesOnEveryRun(): void
    {
        $migration = new Migration1797233815ContentLayoutLabel();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(['id', 'name', 'color', 'created_at', 'updated_at'], $this->getColumnNames('content_layout_label'));
        static::assertSame(['content_layout_id', 'content_layout_label_id', 'created_at'], $this->getColumnNames('content_layout_label_mapping'));
    }

    public function testLabelNameIsUniqueWithItsCaseAndAccents(): void
    {
        (new Migration1797233815ContentLayoutLabel())->update($this->connection);
        $this->insertLabel($this->labelId, 'Label migration test');
        $otherIds = [Uuid::randomBytes(), Uuid::randomBytes()];

        try {
            $this->insertLabel($otherIds[0], 'LABEL MIGRATION TEST');
            $this->insertLabel($otherIds[1], 'Label migratión test');

            $this->expectException(UniqueConstraintViolationException::class);
            $this->insertLabel(Uuid::randomBytes(), 'Label migration test');
        } finally {
            $this->connection->executeStatement('DELETE FROM `content_layout_label` WHERE `id` IN (?)', [$otherIds], [ArrayParameterType::BINARY]);
        }
    }

    public function testDeleteOfALabelRemovesItFromItsLayouts(): void
    {
        (new Migration1797233815ContentLayoutLabel())->update($this->connection);
        $this->insertLabel($this->labelId, 'Label migration test');
        $this->insertMapping();

        $this->connection->delete('content_layout_label', ['id' => $this->labelId]);

        static::assertSame(0, $this->countMappings());
        static::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `content_layout` WHERE `id` = ?', [$this->layoutId]));
    }

    public function testDeleteOfALayoutRemovesItsLabelsButKeepsTheLabel(): void
    {
        (new Migration1797233815ContentLayoutLabel())->update($this->connection);
        $this->insertLabel($this->labelId, 'Label migration test');
        $this->insertMapping();

        $this->connection->delete('content_layout', ['id' => $this->layoutId]);

        static::assertSame(0, $this->countMappings());
        static::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `content_layout_label` WHERE `id` = ?', [$this->labelId]));
    }

    /**
     * @param non-empty-string $table
     *
     * @return list<string>
     */
    private function getColumnNames(string $table): array
    {
        return array_map(static fn (Column $column): string => $column->name, TableHelper::getTable($this->connection, $table)->columns);
    }

    private function insertLabel(string $id, string $name): void
    {
        $this->connection->insert('content_layout_label', [
            'id' => $id,
            'name' => $name,
            'color' => 'teal',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function insertMapping(): void
    {
        $this->connection->insert('content_layout_label_mapping', [
            'content_layout_id' => $this->layoutId,
            'content_layout_label_id' => $this->labelId,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function countMappings(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `content_layout_label_mapping` WHERE `content_layout_label_id` = ?', [$this->labelId]);
    }
}
