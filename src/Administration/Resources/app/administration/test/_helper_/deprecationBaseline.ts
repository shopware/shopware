/**
 * @sw-package framework
 * @private
 */
import { existsSync, readFileSync } from 'node:fs';
import { dirname, isAbsolute, relative, resolve } from 'node:path';
import deprecationBaseline from 'src/core/deprecation-baseline.json';
import { deprecationBaselineKey } from 'src/core/feature';
import { isBaselineUpdateRun } from './isBaselineUpdateRun';
import { isMajorRun, loadFeatureConfig } from '../../scripts/feature-flags';
import { recordUsedBaselineEntry as recordUsedEntry } from './usedBaselineEntries';
import { extensionDeprecationBaselinePath } from './extensionDeprecationBaseline';
import type { RecordedDeprecation } from './deprecations';

/**
 * A Jest run of the Administration: `major` activates a major flag (`composer admin:unit:major`), `default`
 * does not (`composer admin:unit`).
 *
 * @private
 * @example
 * const run: DeprecationRun = 'major';
 */
export type DeprecationRun = 'default' | 'major';

/**
 * The known usages of a deprecated API, per usage site the runs that use it.
 *
 * @private
 * @example
 * { 'sw-order-list > sw-loader': ['default', 'major'], 'src/app/main.ts': ['major'] }
 */
export type BaselinedUsages = Record<string, DeprecationRun[]>;

type Baseline = Record<string, BaselinedUsages>;

const featureConfig = loadFeatureConfig();

// Not `ADMIN_PATH`: an exported shell value may point it at another checkout.
const adminPath = resolve(__dirname, '../..');

// A JSON copy, not `structuredClone`: plugin Jest setups load this file without the jsdom polyfill for it.
const coreBaseline = JSON.stringify(deprecationBaseline);

// Deprecation key → known usages, read on first use. The file stays untouched; specs may extend this copy.
let baseline: Baseline | undefined;

/**
 * The baseline this run checks against: the extension's own in the run of an extension that has one, see
 * `extensionDeprecationBaseline.js`, else core's `src/core/deprecation-baseline.json`. An update run of an
 * extension creates its file, so it may not exist yet.
 *
 * @example
 * loadedBaseline()['oldFunction() is deprecated.']; // { 'src/main.ts': ['major'] }
 */
function loadedBaseline(): Baseline {
    if (baseline) {
        return baseline;
    }

    const extensionBaseline = extensionDeprecationBaselinePath();

    if (!extensionBaseline) {
        baseline = JSON.parse(coreBaseline) as Baseline;
    } else {
        baseline = existsSync(extensionBaseline) ? (JSON.parse(readFileSync(extensionBaseline, 'utf8')) as Baseline) : {};
    }

    return baseline;
}

/**
 * Whether the run is an extension's on `extension-tooling/jest.mjs`, which checks the extension's deprecations
 * against its own baseline: an unasserted one it does not list fails, and one it lists does not throw outside a
 * test either.
 *
 * @private
 * @example
 * if (hasExtensionBaseline()) { … }
 */
export function hasExtensionBaseline(): boolean {
    return extensionDeprecationBaselinePath() !== undefined;
}

/**
 * The usage site as the baseline lists it. An extension's baseline travels with the extension, so a file of the
 * extension is listed relative to its baseline instead of to the Administration.
 *
 * @private
 * @example
 * baselineSite('../../../../../custom/plugins/MyPlugin/src/Resources/app/administration/src/main.ts'); // 'src/main.ts'
 */
export function baselineSite(usageSite: string): string {
    const extensionBaseline = extensionDeprecationBaselinePath();
    const isFileOutsideAdministration = usageSite.startsWith('..');

    if (!extensionBaseline || !isFileOutsideAdministration) {
        return usageSite;
    }

    const site = relative(dirname(extensionBaseline), resolve(adminPath, usageSite));

    return isAbsolute(site) ? usageSite : site;
}

/**
 * The run this Jest worker belongs to, from the feature flags its environment activates.
 *
 * @private
 * @example
 * currentRun(); // 'major' in `composer admin:unit:major`
 */
export function currentRun(): DeprecationRun {
    return isMajorRun(featureConfig, process.env) ? 'major' : 'default';
}

/**
 * Whether the baseline lists the usage site of `entry` as a known usage of its deprecation in the current run,
 * also with `DEPRECATION_BASELINE=update`.
 *
 * @private
 * @example
 * isListed({ message: 'oldFunction() is deprecated.', usageSite: 'src/app/main.ts' }); // false
 */
export function isListed({ message, usageSite }: Pick<RecordedDeprecation, 'message' | 'usageSite'>): boolean {
    return loadedBaseline()[deprecationBaselineKey(message)]?.[baselineSite(usageSite)]?.includes(currentRun()) ?? false;
}

/**
 * Whether `entry` is core's debt in an extension's run: core's baseline lists its message, so the running
 * Administration does not throw for it either, and only core can fix it. Always false in the platform's own run,
 * where core's baseline lists each usage site.
 *
 * @private
 * @example
 * isCoreDebt({ message: 'The component "sw-loader" is deprecated.' }); // true in an extension run, if core lists it
 */
export function isCoreDebt({ message }: Pick<RecordedDeprecation, 'message'>): boolean {
    return hasExtensionBaseline() && Object.hasOwn(deprecationBaseline, deprecationBaselineKey(message));
}

/**
 * Whether the baseline lets the usage of `entry` pass without an assertion: it is listed for the current run, or
 * it is core's debt in an extension's run. With `DEPRECATION_BASELINE=update`, every usage is, as the run rewrites
 * the baseline from them.
 *
 * @private
 * @example
 * isBaselined({ message: 'oldFunction() is deprecated.', usageSite: 'src/app/main.ts' }); // false
 */
export function isBaselined(entry: Pick<RecordedDeprecation, 'message' | 'usageSite'>): boolean {
    return isBaselineUpdateRun() || isListed(entry) || isCoreDebt(entry);
}

/**
 * Tells `deprecationBaselineReporter.js` that the baseline let the usage of `entry` pass, under its baseline key.
 *
 * @private
 * @example
 * recordUsedBaselineEntry({ message: 'oldFunction() is deprecated.', usageSite: 'src/app/main.ts' });
 */
export function recordUsedBaselineEntry({ message, usageSite }: Pick<RecordedDeprecation, 'message' | 'usageSite'>): void {
    recordUsedEntry({ message: deprecationBaselineKey(message), usageSite: baselineSite(usageSite) });
}

/**
 * Lists `message` in the baseline with exactly `callSites` as its known usages, for specs that cover how the
 * baseline behaves. Pair it with `beforeEach(resetBaseline)`: a reset in `afterEach` may run before the setup
 * checks the test's deprecations.
 *
 * @private
 * @example
 * baselineDeprecation({ message: 'oldFunction() is deprecated.', callSites: { 'sw-page > sw-old': ['default', 'major'] } });
 */
export function baselineDeprecation({ message, callSites }: { message: string; callSites: BaselinedUsages }): void {
    loadedBaseline()[message] = callSites;
}

/**
 * Restores the baseline to its file, dropping every entry `baselineDeprecation()` listed, and reads it again on
 * next use, so a spec that switches to an extension baseline gets that one.
 *
 * @private
 * @example
 * beforeEach(resetBaseline);
 */
export function resetBaseline(): void {
    baseline = undefined;
}
