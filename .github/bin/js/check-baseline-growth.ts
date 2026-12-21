/**
 * Fails when an Administration baseline grows compared with the base commit:
 * - eslint-suppressions.json (ESLint): the total of a rule grows;
 * - fallow-baseline.json (Fallow): the total of a finding category grows;
 * - deprecation-baseline.json (Jest): it lists a (message, usage site, run) usage the base commit does not.
 *   Usages are compared as a set, so removing one never pays for adding another, and no config change lets one in.
 * See src/Administration/Resources/app/administration/technical-docs/11-code-quality/01-lint-gate.md.
 */

import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { parseArgs } from 'node:util';

type Suppressions = Record<string, Record<string, { count: number }>>;
/** The Jest deprecation baseline: per message, per usage site, the runs (`default`, `major`) that use it. */
type DeprecationBaseline = Record<string, Record<string, string[]>>;
type Baseline = Record<string, unknown>;

const isFallow = (path: string): boolean => path.endsWith('fallow-baseline.json');
/** Whether `path` is the Jest deprecation baseline, which is compared per usage instead of per total. */
const isDeprecationBaseline = (path: string): boolean => path.endsWith('deprecation-baseline.json');

/** Where an author whose change needs a new deprecation baseline usage learns what to do instead. */
const DEPRECATION_BASELINE_DOC =
    'src/Administration/Resources/app/administration/technical-docs/11-code-quality/01-lint-gate.md#deprecation-baseline';

const git = (...args: string[]): string =>
    execFileSync('git', args, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] });

/** The baseline at `path` on the base commit, `undefined` when it does not exist there. */
const readFromBase = (base: string, path: string): Baseline | undefined => {
    try {
        git('cat-file', '-e', `${base}:${path}`);
    } catch {
        return undefined;
    }

    return JSON.parse(git('show', `${base}:${path}`)) as Baseline;
};

/** The baseline at `path` in the checkout, `undefined` when it does not exist. */
const readFromHead = (path: string): Baseline | undefined =>
    existsSync(path) ? (JSON.parse(readFileSync(path, 'utf8')) as Baseline) : undefined;

const totals = (path: string, baseline: Baseline): Record<string, number> => {
    const result: Record<string, number> = {};
    if (isFallow(path)) {
        // Each finding category is a top-level array, next to metadata such as `kind`
        for (const [category, entries] of Object.entries(baseline)) {
            if (Array.isArray(entries) && entries.length > 0) {
                result[category] = entries.length;
            }
        }

        return result;
    }

    for (const rules of Object.values(baseline as Suppressions)) {
        for (const [rule, { count }] of Object.entries(rules)) {
            result[rule] = (result[rule] ?? 0) + count;
        }
    }

    return result;
};

/**
 * The failures of an ESLint or Fallow baseline: a total that grew, and for ESLint, entries of deleted files.
 * `configChanged` lets a rule or category with no entries at base start from any total.
 */
const checkTotals = (path: string, base: Baseline, head: Baseline, configChanged: boolean): string[] => {
    const failures: string[] = [];
    const baseTotals = totals(path, base);
    const headTotals = totals(path, head);

    for (const rule of [...new Set([...Object.keys(baseTotals), ...Object.keys(headTotals)])].sort()) {
        const before = baseTotals[rule] ?? 0;
        const after = headTotals[rule] ?? 0;
        const grew = after > before && !(before === 0 && configChanged);

        console.log(`  ${rule}: ${before} -> ${after}${grew ? '  <-- grew' : ''}`);
        if (grew) {
            failures.push(`${path}: ${rule} grew from ${before} to ${after}. Fix the new violations instead.`);
        }
    }

    // Entries of a deleted file would let a new violation of the same rule pass elsewhere.
    // `npm run lint:fallow` already fails on them for Fallow.
    for (const file of isFallow(path) ? [] : Object.keys(head)) {
        if (!existsSync(join(dirname(path), file))) {
            failures.push(`${path}: ${file} no longer exists. Run \`npm run lint:fix\` to remove its entries.`);
        }
    }

    return failures;
};

/**
 * Every usage a deprecation baseline lists, keyed by its (message, usage site, run) and described for the log.
 *
 * @example
 * deprecationUsages({ 'old() is deprecated.': { 'sw-page': ['major'] } });
 * // Map { '["old() is deprecated.","sw-page","major"]' => '"sw-page" (major run) of "old() is deprecated."' }
 */
const deprecationUsages = (baseline: Baseline): Map<string, string> => {
    const usages = new Map<string, string>();

    for (const [message, sites] of Object.entries(baseline as DeprecationBaseline)) {
        for (const [site, runs] of Object.entries(sites)) {
            for (const run of runs) {
                usages.set(
                    JSON.stringify([message, site, run]),
                    `${JSON.stringify(site)} (${run} run) of ${JSON.stringify(message)}`,
                );
            }
        }
    }

    return usages;
};

/**
 * The failures of a deprecation baseline: one for each usage the head lists and the base does not.
 */
const checkDeprecationUsages = (path: string, base: Baseline, head: Baseline): string[] => {
    const baseUsages = deprecationUsages(base);
    const headUsages = deprecationUsages(head);
    const added = [...headUsages].filter(([key]) => !baseUsages.has(key)).map(([, usage]) => usage);

    console.log(`  usages: ${baseUsages.size} -> ${headUsages.size}${added.length > 0 ? `  <-- ${added.length} new` : ''}`);

    return added.map(
        (usage) =>
            `${path}: new usage ${usage}. The baseline only shrinks, and a reworded message or renamed usage site is a new usage: guard the use and silence it instead, see ${DEPRECATION_BASELINE_DOC}.`,
    );
};

const { values, positionals: paths } = parseArgs({
    options: { base: { type: 'string' }, config: { type: 'string', multiple: true } },
    allowPositionals: true,
});
const { base, config: configs = [] } = values;

if (!base || configs.length === 0 || paths.length === 0) {
    process.stderr.write('usage: check-baseline-growth.ts --base <sha> --config <file>... <baseline>...\n');
    process.exit(2);
}

// A rule that is new to a baseline may only come in together with a reviewed config change
const configChanged = git('diff', '--name-only', base, '--', ...configs).trim() !== '';
const failures: string[] = [];

for (const path of paths) {
    const baseBaseline = readFromBase(base, path);
    const headBaseline = readFromHead(path);

    console.log(path);
    // A mistyped path would otherwise compare two empty baselines and pass
    if (!baseBaseline && !headBaseline) {
        failures.push(`${path}: exists neither at ${base} nor in the checkout.`);
        continue;
    }

    failures.push(
        ...(isDeprecationBaseline(path)
            ? checkDeprecationUsages(path, baseBaseline ?? {}, headBaseline ?? {})
            : checkTotals(path, baseBaseline ?? {}, headBaseline ?? {}, configChanged)),
    );
}

console.log(`Compared ${paths.length} baseline(s) with ${base}.`);

if (failures.length > 0) {
    process.stderr.write(`${failures.join('\n')}\n`);
    process.exit(1);
}
