<?php declare(strict_types=1);

namespace Shopware\Core\System\CustomEntity\Schema;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableEditor;
use Shopware\Core\Framework\Log\Package;

/**
 * Collects changes across entity definitions, including associations that modify the same table.
 *
 * @internal
 */
#[Package('framework')]
final class CustomEntitySchema
{
    /**
     * @var array<string, TableEditor>
     */
    private array $editors = [];

    public function __construct(private readonly Schema $schema)
    {
    }

    public function hasTable(string $name): bool
    {
        return isset($this->editors[strtolower($name)]) || $this->schema->hasTable($name);
    }

    public function getTable(string $name): Table
    {
        $editor = $this->editors[strtolower($name)] ?? null;

        return $editor?->create() ?? $this->schema->getTable($name);
    }

    public function editTable(string $name): TableEditor
    {
        \assert($name !== '');

        return $this->editors[strtolower($name)] ??= $this->schema->hasTable($name)
            ? $this->schema->getTable($name)->edit()
            : Table::editor()->setUnquotedName($name);
    }

    public function create(): Schema
    {
        if ($this->editors === []) {
            return $this->schema;
        }

        $schema = $this->schema->edit();
        foreach ($this->editors as $name => $editor) {
            if ($this->schema->hasTable($name)) {
                $schema->dropTable($this->schema->getTable($name)->getObjectName());
            }
            $schema->addTable($editor->create());
        }

        return $schema->create();
    }
}
