<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Migration\Baseline;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationException;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 *
 * Base class for the seeders of a baseline. A seeder generates a new id for every entity, so the ids are unique
 * per installation. Other entities are referenced by their natural key, e.g. the ISO code of a country. The
 * content of the entities is defined in the data files of the baseline.
 */
#[Package('framework')]
abstract class AbstractBaselineSeeder implements BaselineSeeder
{
    private ?string $createdAt = null;

    /**
     * @var array<string, string>|null
     */
    private ?array $languageIds = null;

    /**
     * @var array<string, array<string, string>>
     */
    private array $references = [];

    /**
     * The directory with the data files of the baseline. By default, it is the directory `data` next to the
     * directory of the seeder.
     */
    protected function getDataDirectory(): string
    {
        return \dirname((string) (new \ReflectionClass(static::class))->getFileName(), 2) . '/data';
    }

    /**
     * The entities which can be referenced in the data files. A query has to select the natural key and the
     * lower case hex id of all entities.
     *
     * @return array<string, string> the queries indexed by the name of the entity
     */
    protected function getReferenceQueries(): array
    {
        return [];
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function load(string $name): array
    {
        $path = $this->getDataDirectory() . '/' . $name . '.php';
        $data = is_file($path) ? require $path : null;
        if (!\is_array($data)) {
            throw MigrationException::invalidBaselineFile($path, 'Expected the file to return an array.');
        }

        return $data;
    }

    protected function readFile(string $path): string
    {
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw MigrationException::baselineFileNotReadable($path);
        }

        return $content;
    }

    /**
     * Whether the database is created by the installer. The migrations create slightly different base data
     * then, and so do the seeders.
     *
     * @see MigrationStep::isInstallation()
     */
    protected function isInstallation(): bool
    {
        return (bool) EnvironmentHelper::getVariable(MigrationStep::INSTALL_ENVIRONMENT_VARIABLE, false);
    }

    protected function id(): string
    {
        return Uuid::randomBytes();
    }

    protected function liveVersion(): string
    {
        return Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
    }

    /**
     * Inserts a row. Arrays and objects are stored as JSON and `created_at` is set if it is not given.
     *
     * @param array<string, mixed> $row
     */
    protected function insert(Connection $connection, string $table, array $row, bool $withCreatedAt = true): void
    {
        if ($withCreatedAt) {
            $row['created_at'] ??= $this->createdAt ??= (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        }

        // Migrations use this column to tell whether a row was changed. `true` marks a row a covered migration has changed.
        if (($row['updated_at'] ?? null) === true) {
            $row['updated_at'] = $row['created_at'] ?? (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        }

        $columns = [];
        $values = [];
        foreach ($row as $column => $value) {
            $columns[] = '`' . $column . '`';
            $values[] = match (true) {
                \is_array($value), $value instanceof \stdClass => json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION),
                \is_bool($value) => (int) $value,
                default => $value,
            };
        }

        $connection->executeStatement(
            \sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $columns), implode(', ', array_fill(0, \count($values), '?'))),
            $values
        );
    }

    /**
     * Inserts one translation row per locale.
     *
     * @param array<string, string> $foreignKey the columns that reference the translated entity
     * @param array<string, array<string, mixed>> $translations the translated values indexed by locale code
     */
    protected function translate(Connection $connection, string $table, array $foreignKey, array $translations): void
    {
        $languageIds = $this->getLanguageIds($connection);

        foreach ($translations as $locale => $values) {
            $this->insert($connection, $table, [...$foreignKey, 'language_id' => $languageIds[$locale], ...$values]);
        }
    }

    /**
     * Inserts the entities of a data file, each with a new id and its translations.
     *
     * @param array<array-key, mixed> $entities the column values indexed by the natural key, the key `translations` holds the translated values
     * @param array<string, string> $fixedIds the ids of the entities whose id is the same in every installation
     *
     * @return array<array-key, string> the ids of the inserted entities indexed by their natural key
     */
    protected function insertEntities(Connection $connection, string $table, string $keyColumn, array $entities, array $fixedIds = []): array
    {
        $ids = [];
        foreach ($entities as $key => $entity) {
            \assert(\is_array($entity));
            $translations = $entity['translations'] ?? [];
            unset($entity['translations']);

            $ids[$key] = $id = $fixedIds[$key] ?? $this->id();
            $this->insert($connection, $table, ['id' => $id, $keyColumn => $key, ...$entity]);
            $this->translate($connection, $table . '_translation', [$table . '_id' => $id], $translations);
        }

        return $ids;
    }

    /**
     * Replaces the references in a JSON document by the ids of the referenced entities.
     *
     * A reference is written as `@<entity>:<natural key>`, e.g. `@country:DE`, and is enclosed in curly brackets
     * when it is part of a longer text. The reference `@id:<n>` stands for a new id, which is the same for every
     * occurrence of `<n>` in the document.
     */
    protected function resolveReferences(Connection $connection, mixed $document): mixed
    {
        $newIds = [];

        return $this->resolve($connection, $document, $newIds);
    }

    /**
     * @return array<string, string> the ids of the languages indexed by their locale code
     */
    protected function getLanguageIds(Connection $connection): array
    {
        if ($this->languageIds !== null) {
            return $this->languageIds;
        }

        /** @var array<string, string> $languageIds */
        $languageIds = $connection->fetchAllKeyValue('SELECT `locale`.`code`, `language`.`id` FROM `language` INNER JOIN `locale` ON `locale`.`id` = `language`.`translation_code_id`');

        return $this->languageIds = $languageIds;
    }

    /**
     * @return array<string, string> the ids of the rows indexed by the value of the given natural key column
     */
    protected function fetchIds(Connection $connection, string $table, string $keyColumn): array
    {
        /** @var array<string, string> $ids */
        $ids = $connection->fetchAllKeyValue(\sprintf('SELECT `%s`, `id` FROM `%s`', $keyColumn, $table));

        return $ids;
    }

    /**
     * @param array<string, string> $newIds
     */
    private function resolve(Connection $connection, mixed $value, array &$newIds): mixed
    {
        if ($value instanceof \stdClass) {
            return $value;
        }

        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->resolve($connection, $item, $newIds);
            }

            return $value;
        }

        if (!\is_string($value)) {
            return $value;
        }

        if (!preg_match('/^@([a-z_]+):(.+)$/D', $value, $match)) {
            // a reference inside of a text is enclosed in curly brackets
            return preg_replace_callback(
                '/\{(@[a-z_]+:[^}]+)\}/',
                fn (array $reference): string => (string) $this->resolve($connection, $reference[1], $newIds),
                $value
            );
        }

        [, $entity, $key] = $match;
        if ($entity === 'id') {
            return $newIds[$key] ??= Uuid::randomHex();
        }

        $this->references[$entity] ??= $this->fetchReferences($connection, $entity);

        return $this->references[$entity][$key] ?? throw MigrationException::logicError(\sprintf('The baseline data references the unknown %s "%s".', $entity, $key));
    }

    /**
     * @return array<string, string> the hex ids of the entities indexed by their natural key
     */
    private function fetchReferences(Connection $connection, string $entity): array
    {
        $query = $this->getReferenceQueries()[$entity] ?? throw MigrationException::logicError(\sprintf('The baseline data references the unknown entity "%s".', $entity));

        /** @var array<string, string> $references */
        $references = $connection->fetchAllKeyValue($query);

        return $references;
    }
}
