<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Migration\Baseline;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationCollectionLoader;

/**
 * @internal
 *
 * Brings an empty database to the state of the baselines, so a fresh installation only has to execute the
 * migrations that were added after them.
 */
#[Package('framework')]
class BaselineInstaller
{
    private const CREATE_TABLE = '/^CREATE TABLE `([^`]+)`/m';

    public function __construct(private readonly BaselineLocator $locator)
    {
    }

    /**
     * Imports the baselines into a database that has the base schema, but no migrations yet. An import that was
     * interrupted, e.g. by the time limit of a request, is continued.
     *
     * @return bool false if there is no baseline for the given version or the database is already in use, the
     *              migrations then have to create everything that is missing
     */
    public function install(Connection $connection, MigrationCollectionLoader $loader, string $shopwareVersion): bool
    {
        $major = $loader->getLastSafeMajorVersion($shopwareVersion);

        // The first baseline belongs to 6.8. Until that version is released it is only used when the major is simulated.
        if (Feature::isActive('v6.8.0.0')) {
            $major = max($major, BaselineLocator::FIRST_BASELINE_MAJOR);
        }

        $baselines = $this->locator->locate(
            array_keys($loader->collectAllForVersion($shopwareVersion)->getSourceDirectories()),
            $major,
        );

        if ($baselines === []) {
            return false;
        }

        // Migrations are added to this table before the first of them is executed, and the baseline adds the ones
        // it covers together with its data. So nothing but an unfinished import can exist as long as it is empty.
        if ($connection->fetchOne('SELECT 1 FROM `migration` LIMIT 1') !== false) {
            return false;
        }

        $existingTables = array_flip($connection->fetchFirstColumn('SHOW TABLES'));

        try {
            foreach ($baselines as $baseline) {
                foreach ($baseline->getSchemaStatements() as $statement) {
                    // created by an import that was interrupted afterwards
                    if (preg_match(self::CREATE_TABLE, $statement, $match) && isset($existingTables[$match[1]])) {
                        continue;
                    }

                    $connection->executeStatement($statement);
                }
            }

            $connection->transactional(function (Connection $connection) use ($baselines): void {
                foreach ($baselines as $baseline) {
                    foreach ($baseline->getSeeders() as $seeder) {
                        (new $seeder())->seed($connection);
                    }
                }

                $this->markMigrationsAsExecuted($connection, $baselines);
            });
        } catch (\Throwable $e) {
            $this->dropTables($connection, $baselines);

            throw $e;
        }

        return true;
    }

    /**
     * Creating a table cannot be rolled back. After a failed import the tables are removed again, so the
     * installation can also be repeated without the baseline.
     *
     * @param list<Baseline> $baselines
     */
    private function dropTables(Connection $connection, array $baselines): void
    {
        try {
            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');

            foreach ($baselines as $baseline) {
                preg_match_all(self::CREATE_TABLE, implode("\n", $baseline->getSchemaStatements()), $matches);

                foreach ($matches[1] as $table) {
                    $connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
                }
            }

            $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        } catch (\Throwable) {
            // the error that stopped the import is the one to report
        }
    }

    /**
     * @param list<Baseline> $baselines
     */
    private function markMigrationsAsExecuted(Connection $connection, array $baselines): void
    {
        $executedAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');

        $queue = new MultiInsertQueryQueue($connection, 250);
        foreach ($baselines as $baseline) {
            foreach ($baseline->getMigrations() as $class => $creationTimestamp) {
                $queue->addInsert('migration', [
                    'class' => $class,
                    'creation_timestamp' => $creationTimestamp,
                    'update' => $executedAt,
                    'update_destructive' => $executedAt,
                ]);
            }
        }

        $queue->execute();
    }
}
