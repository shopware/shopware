/**
 * @sw-package framework
 */

type ComputedOption = ((vm: unknown) => unknown) | { get: (vm: unknown) => unknown };

/**
 * Reads the deprecated computed `name` of `vm` for core, with the deprecations of `majorFlag` silenced, so an
 * override of it keeps working. Only the `deprecated…` wrapper computeds call it; core reads those.
 *
 * It runs the getter itself instead of reading the cached computed: Vue checks a cached computed that a
 * watcher, another computed or the template depends on again later, outside of the silence, and would
 * report it then. An extension that reads the computed directly still gets the deprecation.
 *
 * The wrapper has no flag check: core reads it only behind a feature guard or inside another deprecated
 * member, so a read that slips past a guard throws in the major instead of quietly returning a default.
 *
 * @private
 * @example
 * deprecatedIsAgenticCommerce() {
 *     return readDeprecatedComputed('V6_8_0_0', this, 'isAgenticCommerce');
 * },
 */
export default function readDeprecatedComputed<TValue>(
    majorFlag: string,
    vm: { $options: { computed: Record<string, ComputedOption> } },
    name: string,
): TValue {
    const computed = vm.$options.computed[name];
    const getter = typeof computed === 'function' ? computed : computed.get;

    // eslint-disable-next-line sw-deprecation-rules/silence-callback-shape -- forwards its caller's major flag
    return Shopware.Feature.silence(majorFlag, () => getter.call(vm, vm) as TValue);
}
