<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Migration\Baseline;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationException;

/**
 * @internal
 *
 * The baseline of one bundle for one major version, stored in `<bundle>/Migration/Baseline/V6_<major>`:
 *  - `schema.sql`: the DDL of all tables the bundle owns
 *  - `migrations.php`: the migrations whose effects the baseline already contains
 *  - `seeders.php`: the seeders that create the bundle's base data
 *
 * A fresh installation imports the baseline instead of executing the migrations listed in it.
 */
#[Package('framework')]
final readonly class Baseline
{
    public const SCHEMA_FILE = 'schema.sql';
    public const MANIFEST_FILE = 'migrations.php';
    public const SEEDER_FILE = 'seeders.php';

    /**
     * Statements in the schema file are separated by this delimiter. The schema file is generated, so the
     * delimiter is guaranteed to not be part of a statement.
     */
    public const STATEMENT_DELIMITER = ";\n\n";

    public function __construct(public string $directory)
    {
    }

    /**
     * A baseline can only replace the migrations when schema, manifest and seeders are all present.
     */
    public function isComplete(): bool
    {
        return is_file($this->getPath(self::SCHEMA_FILE))
            && is_file($this->getPath(self::MANIFEST_FILE))
            && is_file($this->getPath(self::SEEDER_FILE));
    }

    /**
     * @return list<string>
     */
    public function getSchemaStatements(): array
    {
        $path = $this->getPath(self::SCHEMA_FILE);
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw MigrationException::baselineFileNotReadable($path);
        }

        $statements = [];
        foreach (explode(self::STATEMENT_DELIMITER, $content) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $statements[] = $statement;
            }
        }

        return $statements;
    }

    /**
     * @return array<string, int> creation timestamps indexed by migration class name
     */
    public function getMigrations(): array
    {
        $migrations = $this->requireFile(self::MANIFEST_FILE);

        foreach ($migrations as $class => $timestamp) {
            if (!\is_string($class) || !\is_int($timestamp)) {
                throw MigrationException::invalidBaselineFile($this->getPath(self::MANIFEST_FILE), 'Expected a list of creation timestamps indexed by migration class name.');
            }
        }

        /** @var array<string, int> $migrations */
        return $migrations;
    }

    /**
     * @return list<class-string<BaselineSeeder>>
     */
    public function getSeeders(): array
    {
        $seeders = [];
        foreach ($this->requireFile(self::SEEDER_FILE) as $seeder) {
            if (!\is_string($seeder) || !is_subclass_of($seeder, BaselineSeeder::class)) {
                throw MigrationException::invalidBaselineFile($this->getPath(self::SEEDER_FILE), \sprintf('Expected a list of classes implementing "%s".', BaselineSeeder::class));
            }

            $seeders[] = $seeder;
        }

        return $seeders;
    }

    public function getPath(string $file): string
    {
        return $this->directory . '/' . $file;
    }

    /**
     * @return array<mixed>
     */
    private function requireFile(string $file): array
    {
        $path = $this->getPath($file);
        if (!is_file($path)) {
            throw MigrationException::baselineFileNotReadable($path);
        }

        $content = require $path;
        if (!\is_array($content)) {
            throw MigrationException::invalidBaselineFile($path, 'Expected the file to return an array.');
        }

        return $content;
    }
}
