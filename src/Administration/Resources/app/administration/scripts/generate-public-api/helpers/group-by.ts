/**
 * @sw-package framework
 */

/**
 * @private
 *
 * The values by the key `keyOf` gives them, in the order the keys first occur. A value without a key is left out.
 */
export function groupBy<Value, Key>(values: readonly Value[], keyOf: (value: Value) => Key | null): Map<Key, Value[]> {
    const groups = new Map<Key, Value[]>();

    values.forEach((value) => {
        const key = keyOf(value);

        if (key !== null) {
            groups.set(key, [...(groups.get(key) ?? []), value]);
        }
    });

    return groups;
}
