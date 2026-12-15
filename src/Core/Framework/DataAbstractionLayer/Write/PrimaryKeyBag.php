<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Write;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
class PrimaryKeyBag
{
    /**
     * @var array<string, array<string, array<string, string>>>
     */
    private array $primaryKeys = [];

    /**
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $existences = [];

    private bool $prefetchingCompleted = false;

    /**
     * @param array<string, string> $primaryKey
     */
    public function add(EntityDefinition $definition, array $primaryKey): void
    {
        $key = $this->getCacheKey($primaryKey);
        $this->primaryKeys[$definition->getEntityName()][$key] = $primaryKey;
    }

    /**
     * @return array<string, array<string, array<string, string>>>
     */
    public function getPrimaryKeys(): array
    {
        return $this->primaryKeys;
    }

    /**
     * @param array<string, string> $primaryKey
     */
    public function hasExistence(EntityDefinition $definition, array $primaryKey): bool
    {
        $key = $this->getCacheKey($primaryKey);

        return isset($this->existences[$definition->getEntityName()][$key]);
    }

    /**
     * @param array<string, string> $primaryKey
     * @param array<string, mixed> $state
     */
    public function addExistenceState(EntityDefinition $definition, array $primaryKey, array $state): void
    {
        $key = $this->getCacheKey($primaryKey);
        $this->existences[$definition->getEntityName()][$key] = $state;
    }

    /**
     * @param array<string, string> $primaryKey
     *
     * @return array<string, mixed>|null
     */
    public function getExistenceState(EntityDefinition $definition, array $primaryKey): ?array
    {
        return $this->existences[$definition->getEntityName()][$this->getCacheKey($primaryKey)] ?? null;
    }

    public function setPrefetchingCompleted(bool $completed): void
    {
        $this->prefetchingCompleted = $completed;
    }

    public function isPrefetchingCompleted(): bool
    {
        return $this->prefetchingCompleted;
    }

    /**
     * @param array<string, string> $primaryKey
     */
    private function getCacheKey(array $primaryKey): string
    {
        return implode('_', $primaryKey);
    }
}
