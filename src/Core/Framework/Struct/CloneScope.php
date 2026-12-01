<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Struct;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class CloneScope
{
    /**
     * @var \WeakMap<object, object>|null
     */
    private static ?\WeakMap $copies = null;

    /**
     * @template TObject of object
     *
     * @param TObject $object
     *
     * @return TObject
     */
    public static function copy(object $object): object
    {
        if (self::$copies === null) {
            return clone $object;
        }

        /** @var TObject $copy */
        $copy = self::$copies[$object] ??= clone $object;

        return $copy;
    }

    /**
     * @template TArray of array<mixed>
     *
     * @param TArray $array
     *
     * @return TArray
     */
    public static function copyArray(array $array): array
    {
        $copy = [];

        foreach ($array as $index => $value) {
            if (\is_object($value) && !$value instanceof \UnitEnum) {
                $copy[$index] = self::copy($value);
            } elseif (\is_array($value)) {
                $copy[$index] = self::copyArray($value);
            } else {
                $copy[$index] = $value;
            }
        }

        /** @var TArray $copy */
        return $copy;
    }

    /**
     * @template TResult
     *
     * @param \Closure(): TResult $copy
     *
     * @return TResult
     */
    public static function shared(\Closure $copy): mixed
    {
        return self::run(new \WeakMap(), $copy);
    }

    /**
     * @template TResult
     *
     * @param \Closure(): TResult $copy
     *
     * @return TResult
     */
    public static function isolated(\Closure $copy): mixed
    {
        return self::run(null, $copy);
    }

    /**
     * @template TResult
     *
     * @param \WeakMap<object, object>|null $copies
     * @param \Closure(): TResult $copy
     *
     * @return TResult
     */
    private static function run(?\WeakMap $copies, \Closure $copy): mixed
    {
        $outer = self::$copies;
        self::$copies = $copies;

        try {
            return $copy();
        } finally {
            self::$copies = $outer;
        }
    }
}
