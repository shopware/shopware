<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Doctrine\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class MultiInsertQueryQueueTest extends TestCase
{
    use IntegrationTestBehaviour;

    public function testNullableDatetime(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $query = new MultiInsertQueryQueue($connection);

        $date = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $catA = Uuid::randomBytes();
        $catB = Uuid::randomBytes();

        $query->addInsert(
            'category',
            [
                'id' => $catA,
                'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'type' => CategoryDefinition::TYPE_LINK,
                'created_at' => $date,
                'updated_at' => null,
            ]
        );
        $query->addInsert(
            'category',
            [
                'id' => $catB,
                'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'type' => CategoryDefinition::TYPE_LINK,
                'created_at' => $date,
                'updated_at' => $date,
            ]
        );

        $query->execute();

        $actualA = $connection->fetchOne('SELECT updated_at FROM `category` WHERE id = :id', ['id' => $catA]);

        static::assertNotFalse($actualA);
        static::assertNull($actualA);

        $actualB = $connection->fetchOne('SELECT updated_at FROM `category` WHERE id = :id', ['id' => $catB]);

        static::assertNotFalse($actualB);
        static::assertSame($date, $actualB);
    }

    public function testAddUpdateFieldOnDuplicateKey(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $query = new MultiInsertQueryQueue($connection);

        $date = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $categoryId = Uuid::randomBytes();

        $query->addInsert(
            'category',
            [
                'id' => $categoryId,
                'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'type' => CategoryDefinition::TYPE_LINK,
                'created_at' => $date,
            ]
        );
        $query->addInsert(
            'category',
            [
                'id' => $categoryId,
                'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'type' => CategoryDefinition::TYPE_FOLDER,
                'created_at' => $date,
            ]
        );

        $query->addUpdateFieldOnDuplicateKey('category', 'type');
        $query->execute();

        $type = $connection->fetchOne('SELECT type FROM `category` WHERE id = :id', ['id' => $categoryId]);

        static::assertNotFalse($type);
        static::assertSame(CategoryDefinition::TYPE_FOLDER, $type);
    }

    public function testAddInserts(): void
    {
        $catA = Uuid::randomBytes();
        $catB = Uuid::randomBytes();

        $date = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $inserts = [
            [
                'id' => $catA,
                'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'type' => CategoryDefinition::TYPE_LINK,
                'created_at' => $date,
                'updated_at' => null,
            ],
            [
                'id' => $catB,
                'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'type' => CategoryDefinition::TYPE_LINK,
                'created_at' => $date,
                'updated_at' => null,
            ],
        ];

        $connection = static::getContainer()->get(Connection::class);
        $query = new MultiInsertQueryQueue($connection);
        $query->addInserts('category', $inserts);
        $query->execute();

        $rows = $connection->fetchFirstColumn(
            'SELECT id FROM `category` WHERE id IN(:ids)',
            ['ids' => [$catA, $catB]],
            ['ids' => ArrayParameterType::BINARY]
        );

        static::assertSame([$catA, $catB], $rows);
    }

    public function testDalWriteCreatesNoSavepointForItsInserts(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $countSavepoints = static fn (): int => (int) $connection->fetchAllKeyValue('SHOW SESSION STATUS LIKE \'Com_savepoint\'')['Com_savepoint'];

        $before = $countSavepoints();
        static::getContainer()->get('tag.repository')->create([['name' => 'test']], Context::createDefaultContext());

        // The write itself is nested in the transaction of the test
        static::assertSame(1, $countSavepoints() - $before);
    }
}
