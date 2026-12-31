<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Migration;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\MultiInsertQueryQueue;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
class MigrationCollection
{
    /**
     * @var array<class-string<MigrationStep>, MigrationStep>|null
     */
    private ?array $migrationSteps = null;

    /**
     * @internal
     */
    public function __construct(
        private readonly MigrationSource $migrationSource,
        private readonly MigrationRuntime $migrationRuntime,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger
    ) {
    }

    public function getName(): string
    {
        return $this->migrationSource->getName();
    }

    /**
     * @internal
     *
     * @return array<string, string> the migration namespaces indexed by their directory
     */
    public function getSourceDirectories(): array
    {
        return $this->migrationSource->getSourceDirectories();
    }

    public function sync(): void
    {
        $insertQuery = new MultiInsertQueryQueue($this->connection, 250, true);

        foreach ($this->getMigrationSteps() as $className => $migrationStep) {
            $insertQuery->addInsert('migration', $this->getMigrationData($className, $migrationStep));
        }

        $insertQuery->execute();
    }

    /**
     * @return \Generator<class-string<MigrationStep>>
     */
    public function migrateInSteps(?int $until = null, ?int $limit = null): \Generator
    {
        return $this->migrationRuntime->migrate($this->migrationSource, $until, $limit);
    }

    /**
     * @return array<class-string<MigrationStep>>
     */
    public function migrateInPlace(?int $until = null, ?int $limit = null): array
    {
        return iterator_to_array($this->migrateInSteps($until, $limit));
    }

    /**
     * @return \Generator<class-string<MigrationStep>>
     */
    public function migrateDestructiveInSteps(?int $until = null, ?int $limit = null): \Generator
    {
        return $this->migrationRuntime->migrateDestructive($this->migrationSource, $until, $limit);
    }

    /**
     * @return array<class-string<MigrationStep>>
     */
    public function migrateDestructiveInPlace(?int $until = null, ?int $limit = null): array
    {
        return iterator_to_array($this->migrateDestructiveInSteps($until, $limit));
    }

    /**
     * @return array<class-string<MigrationStep>>
     */
    public function getExecutableMigrations(?int $until = null, ?int $limit = null): array
    {
        return $this->migrationRuntime->getExecutableMigrations($this->migrationSource, $until, $limit);
    }

    /**
     * @return array<class-string<MigrationStep>>
     */
    public function getExecutableDestructiveMigrations(?int $until = null, ?int $limit = null): array
    {
        return $this->migrationRuntime->getExecutableDestructiveMigrations($this->migrationSource, $until, $limit);
    }

    public function getTotalMigrationCount(?int $until = null, ?int $limit = null): int
    {
        return $this->migrationRuntime->getTotalMigrationCount($this->migrationSource, $until, $limit);
    }

    /**
     * @return array<class-string<MigrationStep>, MigrationStep>
     */
    public function getMigrationSteps(): array
    {
        $this->ensureStepsLoaded();

        return $this->migrationSteps ?? [];
    }

    /**
     * @return list<int>
     */
    public function getActiveMigrationTimestamps(): array
    {
        $activeMigrations = [];

        foreach ($this->getMigrationSteps() as $migration) {
            $activeMigrations[] = $migration->getPlausibleCreationTimestamp();
        }

        return $activeMigrations;
    }

    /**
     * @param class-string<MigrationStep> $className
     *
     * @return array{class: class-string<MigrationStep>, creation_timestamp: int, update?: string, update_destructive?: string, message?: string}
     */
    private function getMigrationData(string $className, MigrationStep $migrationStep): array
    {
        return [
            'class' => $className,
            'creation_timestamp' => $migrationStep->getPlausibleCreationTimestamp(),
        ];
    }

    private function ensureStepsLoaded(): void
    {
        if ($this->migrationSteps !== null) {
            return;
        }

        $this->migrationSteps = [];
        foreach ($this->loadMigrationSteps() as $name => $step) {
            $this->migrationSteps[$name] = $step;
        }
    }

    /**
     * @return array<class-string<MigrationStep>, MigrationStep>
     */
    private function loadMigrationSteps(): array
    {
        $migrations = [];

        foreach ($this->migrationSource->getSourceDirectories() as $directory => $namespace) {
            if (!is_readable($directory)) {
                $this->logger->warning(
                    'Migration directory "{directory}" for namespace "{namespace}" does not exist or is not readable.',
                    [
                        'directory' => $directory,
                        'namespace' => $namespace,
                    ]
                );

                continue;
            }

            $classFiles = scandir($directory, \SCANDIR_SORT_ASCENDING);
            if (!$classFiles) {
                continue;
            }

            foreach ($classFiles as $classFileName) {
                $path = $directory . '/' . $classFileName;
                $className = $namespace . '\\' . pathinfo($classFileName, \PATHINFO_FILENAME);

                if (pathinfo($path, \PATHINFO_EXTENSION) !== 'php') {
                    continue;
                }

                if (!class_exists($className) && !trait_exists($className) && !interface_exists($className)) {
                    throw MigrationException::invalidMigrationClass($className, $path);
                }

                if (!is_subclass_of($className, MigrationStep::class)) {
                    continue;
                }

                $migrations[$className] = new $className();
            }
        }

        return $migrations;
    }
}
