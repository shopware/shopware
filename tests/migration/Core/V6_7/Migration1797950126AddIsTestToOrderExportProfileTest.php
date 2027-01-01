<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797950126AddIsTestToOrderExportProfile;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1797950126AddIsTestToOrderExportProfile::class)]
class Migration1797950126AddIsTestToOrderExportProfileTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    private Migration1797950126AddIsTestToOrderExportProfile $migration;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->connection->delete('import_export_profile', ['technical_name' => 'default_orders']);

        $this->migration = new Migration1797950126AddIsTestToOrderExportProfile();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797950126, $this->migration->getCreationTimestamp());
    }

    /**
     * @param list<array{key: string, mappedKey: string, position?: int}> $mapping
     */
    #[DataProvider('defaultOrderProfileProvider')]
    public function testAppendsTheColumnToTheDefaultOrderProfileOnce(array $mapping, int $expectedPosition): void
    {
        $this->createProfile('default_orders', true, json_encode($mapping, \JSON_THROW_ON_ERROR));

        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        static::assertSame(
            [...$mapping, ['key' => 'isTest', 'mappedKey' => 'is_test', 'position' => $expectedPosition]],
            json_decode((string) $this->fetchMapping('default_orders'), true, 512, \JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return iterable<string, array{list<array{key: string, mappedKey: string, position?: int}>, int}>
     */
    public static function defaultOrderProfileProvider(): iterable
    {
        yield 'after the highest position' => [
            [
                ['key' => 'orderDateTime', 'mappedKey' => 'order_date_time', 'position' => 23],
                ['key' => 'id', 'mappedKey' => 'id', 'position' => 0],
            ],
            24,
        ];

        yield 'columns without positions' => [
            [
                ['key' => 'id', 'mappedKey' => 'id'],
                ['key' => 'orderNumber', 'mappedKey' => 'order_number'],
            ],
            1,
        ];
    }

    public function testFindsTheDefaultProfileWhenACopyHasItsTechnicalName(): void
    {
        $mapping = '[{"key":"id","mappedKey":"id","position":0}]';
        $this->createProfile('default_orders', false, $mapping);
        $this->createProfile('default_orders_1', true, $mapping);

        $this->migration->update($this->connection);

        static::assertSame($mapping, $this->fetchMapping('default_orders'));
        static::assertStringContainsString('"isTest"', (string) $this->fetchMapping('default_orders_1'));
    }

    #[DataProvider('untouchedProfileProvider')]
    public function testLeavesOtherProfilesAlone(string $technicalName, bool $systemDefault, ?string $mapping): void
    {
        $this->createProfile($technicalName, $systemDefault, $mapping);

        $this->migration->update($this->connection);

        static::assertSame($mapping, $this->fetchMapping($technicalName));
    }

    /**
     * @return iterable<string, array{string, bool, ?string}>
     */
    public static function untouchedProfileProvider(): iterable
    {
        $mapping = '[{"key":"id","mappedKey":"id","position":0}]';

        yield 'own profile' => ['default_orders_1', false, $mapping];
        yield 'default profile of an extension' => ['default_orders_extension', true, $mapping];
        yield 'default profile without a mapping' => ['default_orders', true, null];
    }

    private function createProfile(string $technicalName, bool $systemDefault, ?string $mapping): void
    {
        $this->connection->insert('import_export_profile', [
            'id' => Uuid::randomBytes(),
            'technical_name' => $technicalName,
            'system_default' => (int) $systemDefault,
            'source_entity' => 'order',
            'type' => 'export',
            'file_type' => 'text/csv',
            'mapping' => $mapping,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function fetchMapping(string $technicalName): ?string
    {
        $mapping = $this->connection->fetchOne(
            'SELECT `mapping` FROM `import_export_profile` WHERE `technical_name` = :technicalName',
            ['technicalName' => $technicalName]
        );
        static::assertNotFalse($mapping);

        return $mapping;
    }
}
