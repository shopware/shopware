<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1787130172BackfillDocumentTypeName;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(Migration1787130172BackfillDocumentTypeName::class)]
class Migration1787130172BackfillDocumentTypeNameTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testUpdateBackfillsTypeNameFromDocumentTypeId(): void
    {
        $configId = $this->connection->fetchOne('SELECT `id` FROM `document_base_config` WHERE `document_type_id` IS NOT NULL LIMIT 1');
        static::assertIsString($configId);

        $expected = $this->connection->fetchOne(
            'SELECT `type`.`technical_name`
             FROM `document_base_config` AS `config`
             INNER JOIN `document_type` AS `type` ON `type`.`id` = `config`.`document_type_id`
             WHERE `config`.`id` = :id',
            ['id' => $configId]
        );
        static::assertIsString($expected);

        $this->connection->executeStatement('UPDATE `document_base_config` SET `type_name` = NULL WHERE `id` = :id', ['id' => $configId]);

        $migration = new Migration1787130172BackfillDocumentTypeName();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $actual = $this->connection->fetchOne('SELECT `type_name` FROM `document_base_config` WHERE `id` = :id', ['id' => $configId]);
        static::assertSame($expected, $actual);
    }

    public function testUpdateBackfillsDocumentsBeyondTheFirstBatch(): void
    {
        $documentType = $this->connection->fetchAssociative('SELECT `id`, `technical_name` FROM `document_type` LIMIT 1');
        static::assertIsArray($documentType);

        $documentIds = [];
        for ($i = 0; $i < 1001; ++$i) {
            $documentIds[] = Uuid::randomBytes();
        }

        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($documentIds as $documentId) {
                $this->connection->insert('document', [
                    'id' => $documentId,
                    'document_type_id' => $documentType['id'],
                    'order_id' => Uuid::randomBytes(),
                    'order_version_id' => Uuid::randomBytes(),
                    'type_name' => null,
                    'deep_link_code' => Uuid::randomHex(),
                    'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
                ]);
            }
        } finally {
            $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }

        try {
            (new Migration1787130172BackfillDocumentTypeName())->update($this->connection);

            $typeNames = $this->connection->fetchFirstColumn(
                'SELECT `type_name` FROM `document` WHERE `id` IN (:ids)',
                ['ids' => $documentIds],
                ['ids' => ArrayParameterType::BINARY]
            );
            static::assertCount(1001, $typeNames);
            static::assertSame([$documentType['technical_name']], array_values(array_unique($typeNames)));
        } finally {
            $this->connection->executeStatement(
                'DELETE FROM `document` WHERE `id` IN (:ids)',
                ['ids' => $documentIds],
                ['ids' => ArrayParameterType::BINARY]
            );
        }
    }
}
