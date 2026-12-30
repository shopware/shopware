<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Sync;

use Shopware\Core\Framework\DataAbstractionLayer\Exception\EntityNotFoundException;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
abstract class AbstractFkResolver
{
    /**
     * Returns the unique name for the resolver which is used to identify for fk resolving hash map
     */
    abstract public static function getName(): string;

    /**
     * @param array<FkReference> $map
     *
     * @throws EntityNotFoundException
     *
     * @return array<FkReference>
     */
    abstract public function resolve(array $map): array;

    /**
     * Resolvers have to match values like the database does, which ignores the case
     *
     * @internal
     */
    final protected static function normalizeFkValue(mixed $value): string
    {
        return \mb_strtolower((string) $value);
    }

    /**
     * @internal
     *
     * @param array<array-key, mixed> $ids ids indexed by the stored value
     *
     * @return array<array-key, mixed>
     */
    final protected static function normalizeFkKeys(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $value => $id) {
            $normalized[self::normalizeFkValue($value)] = $id;
        }

        return $normalized;
    }
}
