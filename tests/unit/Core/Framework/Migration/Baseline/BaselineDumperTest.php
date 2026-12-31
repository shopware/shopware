<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Baseline;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\BaselineDumper;
use Shopware\Core\Framework\Migration\MigrationException;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(BaselineDumper::class)]
class BaselineDumperTest extends TestCase
{
    private const BUNDLE_TABLES = [
        'admin_elasticsearch_index_task',
        'app_administration_snippet',
        'elasticsearch_index_task',
        'theme',
        'theme_child',
        'theme_media',
        'theme_sales_channel',
        'theme_translation',
    ];

    /**
     * @var list<string> what the dumper has read from the database
     */
    private array $checks = [];

    public function testGetBundles(): void
    {
        static::assertSame(
            ['Core', 'Storefront', 'Administration', 'Elasticsearch'],
            (new BaselineDumper(static::createStub(Connection::class)))->getBundles()
        );
    }

    public function testDatabaseWithCompletelyExecutedMigrationsIsDumpable(): void
    {
        $this->createDumper(foreignKeys: [
            ['table' => 'product', 'referenced' => 'tax'],
            ['table' => 'theme_media', 'referenced' => 'theme'],
            ['table' => 'theme_media', 'referenced' => 'media'],
        ])->assertDumpable();

        static::assertSame(
            ['migrations', 'triggers', 'views', 'routines', 'tables', 'foreign keys'],
            $this->checks,
            'The foreign keys are checked last, so every check has passed'
        );
    }

    /**
     * @param array<string, mixed> $state
     */
    #[DataProvider('notDumpableProvider')]
    public function testAssertDumpableThrows(array $state, string $reason): void
    {
        $this->expectExceptionObject(MigrationException::baselineDumpFailed($reason));

        $this->createDumper(...$state)->assertDumpable();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function notDumpableProvider(): iterable
    {
        yield 'pending migrations' => [
            ['pendingMigrations' => 3],
            '3 migrations are not executed completely, including their destructive part.',
        ];

        yield 'triggers' => [
            ['triggers' => ['product_update', 'order_insert']],
            'A baseline only contains tables, but the database has triggers: product_update, order_insert.',
        ];

        yield 'views' => [
            ['views' => ['product_view']],
            'A baseline only contains tables, but the database has views: product_view.',
        ];

        yield 'routines' => [
            ['routines' => ['calculate']],
            'A baseline only contains tables, but the database has routines: calculate.',
        ];

        yield 'missing bundle tables' => [
            ['tables' => ['product', 'app_administration_snippet', 'admin_elasticsearch_index_task', 'elasticsearch_index_task']],
            'The tables theme, theme_child, theme_media, theme_sales_channel, theme_translation of the bundle "Storefront" do not exist.',
        ];

        yield 'core table references bundle table' => [
            ['foreignKeys' => [['table' => 'sales_channel', 'referenced' => 'theme']]],
            'The table "sales_channel" (Core) references the table "theme" (Storefront), but a bundle may only reference its own tables and the ones of the core.',
        ];

        yield 'bundle table references table of other bundle' => [
            ['foreignKeys' => [['table' => 'theme', 'referenced' => 'app_administration_snippet']]],
            'The table "theme" (Storefront) references the table "app_administration_snippet" (Administration), but a bundle may only reference its own tables and the ones of the core.',
        ];
    }

    public function testDumpSchemaOfCore(): void
    {
        $dumper = $this->createDumper(
            tables: ['migration', 'plugin', 'product', 'tax', ...self::BUNDLE_TABLES],
            definitions: [
                'product' => "CREATE TABLE `product` (\n"
                    . "  `id` binary(16) NOT NULL,\n"
                    . "  `auto_increment` int NOT NULL AUTO_INCREMENT,\n"
                    . "  `name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,\n"
                    . "  `type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'COLLATE utf8mb4_unicode_ci',\n"
                    . "  `number` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,\n"
                    . "  `ean` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,\n"
                    . "  `description` longtext COLLATE utf8mb4_unicode_ci,\n"
                    . "  PRIMARY KEY (`id`)\n"
                    . ') ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'tax' => "CREATE TABLE `tax` (\n  `id` binary(16) NOT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            ]
        );

        $expected = <<<'SQL'
        -- Generated by `bin/console database:dump-baseline`. Do not edit by hand.
        SET FOREIGN_KEY_CHECKS = 0;

        CREATE TABLE `product` (
          `id` binary(16) NOT NULL,
          `auto_increment` int NOT NULL AUTO_INCREMENT,
          `name` varchar(255) DEFAULT NULL,
          `type` varchar(32) NOT NULL DEFAULT 'COLLATE utf8mb4_unicode_ci',
          `number` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
          `ean` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
          `description` longtext,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

        CREATE TABLE `tax` (
          `id` binary(16) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        SET FOREIGN_KEY_CHECKS = 1;

        SQL;

        static::assertSame($expected, $dumper->dumpSchema(BaselineDumper::CORE));
    }

    public function testDumpSchemaOfBundleOnlyContainsItsTables(): void
    {
        $dumper = $this->createDumper(definitions: [
            'app_administration_snippet' => 'CREATE TABLE `app_administration_snippet` (`id` binary(16) NOT NULL)',
        ]);

        static::assertSame(
            "-- Generated by `bin/console database:dump-baseline`. Do not edit by hand.\nSET FOREIGN_KEY_CHECKS = 0;\n\n"
            . "CREATE TABLE `app_administration_snippet` (`id` binary(16) NOT NULL);\n\nSET FOREIGN_KEY_CHECKS = 1;\n",
            $dumper->dumpSchema('Administration')
        );
    }

    public function testDumpSchemaThrowsIfDefinitionIsNotReadable(): void
    {
        $this->expectExceptionObject(MigrationException::baselineDumpFailed('Could not read the definition of the table "product".'));

        $this->createDumper()->dumpSchema(BaselineDumper::CORE);
    }

    public function testDumpSchemaThrowsIfDefinitionContainsTheStatementDelimiter(): void
    {
        $this->expectExceptionObject(MigrationException::baselineDumpFailed('The definition of the table "product" contains the statement delimiter.'));

        $this->createDumper(definitions: ['product' => "CREATE TABLE `product` (`id` int COMMENT 'a;\n\nb')"])->dumpSchema(BaselineDumper::CORE);
    }

    public function testDumpManifest(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturnCallback(static function (string $sql, array $params): array {
            static::assertStringContainsString('ORDER BY `creation_timestamp`, `class`', $sql);
            static::assertSame(['namespace' => 'Shopware\\\\Storefront\\\\Migration\\\\%'], $params);

            return [
                'Shopware\Storefront\Migration\V6_3\Migration1536232700Theme' => '1536232700',
                'Shopware\Storefront\Migration\V6_5\Migration1688644407ThemeAddThemeConfig' => 1688644407,
            ];
        });

        $expected = <<<'PHP'
        <?php declare(strict_types=1);

        // Generated by `bin/console database:dump-baseline`. Do not edit by hand.

        return [
            'Shopware\\Storefront\\Migration\\V6_3\\Migration1536232700Theme' => 1536232700,
            'Shopware\\Storefront\\Migration\\V6_5\\Migration1688644407ThemeAddThemeConfig' => 1688644407,
        ];

        PHP;

        static::assertSame($expected, (new BaselineDumper($connection))->dumpManifest('Storefront'));
    }

    public function testDumpData(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['empty', 'migration', 'tax']);
        $connection->method('fetchAllAssociative')->willReturnCallback(static fn (string $sql): array => $sql !== 'SELECT * FROM `tax`' ? [] : [[
            'id' => hex2bin('0a1b'),
            'name' => 'Standard rate',
            'tax_rate' => '19.00',
            'position' => 1,
            'custom_fields' => '{}',
            'payload' => '[{"a":1}]',
            'broken' => '{broken',
            'updated_at' => null,
        ]]);
        $connection->method('fetchAllKeyValue')->willReturn([
            'id' => 'binary',
            'name' => 'varchar',
            'tax_rate' => 'decimal',
            'position' => 'int',
            'custom_fields' => 'json',
            'payload' => 'longtext',
            'broken' => 'LONGTEXT',
            'updated_at' => 'datetime',
        ]);

        $data = iterator_to_array((new BaselineDumper($connection))->dumpData());

        static::assertSame(['tax'], array_keys($data));
        static::assertCount(1, $data['tax']);

        $row = $data['tax'][0];
        static::assertSame('0x0a1b', $row['id']);
        static::assertSame('Standard rate', $row['name']);
        static::assertSame('19.00', $row['tax_rate']);
        static::assertSame(1, $row['position']);
        static::assertEquals(new \stdClass(), $row['custom_fields']);
        static::assertEquals([(object) ['a' => 1]], $row['payload']);
        static::assertSame('{broken', $row['broken']);
        static::assertNull($row['updated_at']);
    }

    /**
     * @param list<string> $triggers
     * @param list<string> $views
     * @param list<string> $routines
     * @param list<string>|null $tables
     * @param list<array{table: string, referenced: string}> $foreignKeys
     * @param array<string, string> $definitions
     */
    private function createDumper(
        int $pendingMigrations = 0,
        array $triggers = [],
        array $views = [],
        array $routines = [],
        ?array $tables = null,
        array $foreignKeys = [],
        array $definitions = [],
    ): BaselineDumper {
        $tables ??= ['migration', 'plugin', 'product', ...self::BUNDLE_TABLES];

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(function () use ($pendingMigrations): string {
            $this->checks[] = 'migrations';

            return (string) $pendingMigrations;
        });
        $connection->method('fetchFirstColumn')->willReturnCallback(function (string $sql) use ($triggers, $views, $routines, $tables): array {
            $result = match (true) {
                str_contains($sql, 'information_schema.TRIGGERS') => ['triggers', $triggers],
                str_contains($sql, 'information_schema.VIEWS') => ['views', $views],
                str_contains($sql, 'information_schema.ROUTINES') => ['routines', $routines],
                default => ['tables', $tables],
            };
            $this->checks[] = $result[0];

            return $result[1];
        });
        $connection->method('fetchAllAssociative')->willReturnCallback(function () use ($foreignKeys): array {
            $this->checks[] = 'foreign keys';

            return $foreignKeys;
        });
        $connection->method('fetchAssociative')->willReturnCallback(static function (string $sql) use ($definitions): array|false {
            static::assertSame(1, preg_match('/^SHOW CREATE TABLE `(\w+)`$/D', $sql, $match));

            return isset($definitions[$match[1]]) ? ['Table' => $match[1], 'Create Table' => $definitions[$match[1]]] : false;
        });

        return new BaselineDumper($connection);
    }
}
