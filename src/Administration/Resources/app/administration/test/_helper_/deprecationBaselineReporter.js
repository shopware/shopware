/**
 * @sw-package framework
 * @private
 *
 * Keeps `src/core/deprecation-baseline.json`, or an extension's own baseline, in step with the specs (see
 * `deprecationBaseline.ts`). After a full,
 * green run it fails on usages the baseline lists for this run that no spec needed, or with
 * `DEPRECATION_BASELINE=update` rewrites this run's markings from the usages the workers let pass. A shard of a full
 * run cannot check on its own: it writes its used entries for `checkDeprecationBaselineShards.js`.
 */
const { createHash } = require('node:crypto');
const { existsSync, mkdirSync, readFileSync, realpathSync, writeFileSync } = require('node:fs');
const { basename, dirname, join, relative, sep } = require('node:path');
const { isBaselineUpdateRun } = require('./isBaselineUpdateRun');
const {
    startCollectingUsedBaselineEntries,
    stopCollectingUsedBaselineEntries,
    usedBaselineEntries,
} = require('./usedBaselineEntries');

class DeprecationBaselineReporter {
    /**
     * @param {object} globalConfig Jest's global config, to tell a full run from a filtered one.
     * @param {{ baselinePath: string, run: 'default' | 'major', shardUsedEntriesDirectory?: string, updateCommand?: string }} options
     *        `run`: whether the run activates a major. `shardUsedEntriesDirectory`: where a shard writes its used entries.
     *        `updateCommand`: the command whose update run rewrites the markings of `run`, by default the composer
     *        command of the platform's own run.
     */
    constructor(globalConfig, { baselinePath, run, shardUsedEntriesDirectory, updateCommand }) {
        this.globalConfig = globalConfig;
        this.baselinePath = baselinePath;
        this.run = run;
        this.shardUsedEntriesDirectory = shardUsedEntriesDirectory;
        this.updateCommand = updateCommand ?? platformUpdateCommand(run);
    }

    onRunStart() {
        this.error = undefined;
        // The workers start after this, so they record into this run's collection.
        startCollectingUsedBaselineEntries();
    }

    onRunComplete(_testContexts, results) {
        const usedEntries = usedBaselineEntries();
        stopCollectingUsedBaselineEntries();
        const isUpdate = isBaselineUpdateRun();

        if (!isFullRun(this.globalConfig)) {
            if (isUpdate) {
                this.fail(
                    `DEPRECATION_BASELINE=update needs a full run without filters: DEPRECATION_BASELINE=update ${this.updateCommand}`,
                );
            } else if (this.shardUsedEntriesDirectory && isShardOfFullRun(this.globalConfig)) {
                // A failed shard fails the run anyway, and its used entries are incomplete.
                if (isGreen(results)) {
                    this.writeShardUsedEntries(usedEntries);
                }
            } else if (process.env.CI) {
                // CI logs show the check did not run; locally, filtered runs are the norm.
                this.log('Deprecation baseline: skipped the stale check, because the run is filtered.');
            }

            return;
        }

        // A failed spec may have stopped before some of its usages, so its used entries are incomplete.
        if (!isGreen(results)) {
            if (isUpdate) {
                this.fail(`DEPRECATION_BASELINE=update did not write ${this.baselinePath}: fix the failing specs first.`);
            }

            return;
        }

        // An extension's first update run creates its baseline.
        const baseline = existsSync(this.baselinePath) ? JSON.parse(readFileSync(this.baselinePath, 'utf8')) : {};

        if (isUpdate) {
            writeFileSync(this.baselinePath, `${JSON.stringify(markRun(baseline, usedEntries, this.run), null, 4)}\n`);
            this.log(`Deprecation baseline: marked the ${usedEntries.length} usages of the ${this.run} run.`);

            return;
        }

        const stale = findStale(baseline, usedEntries, this.run);

        if (stale.length > 0) {
            this.fail(staleMessage(this.run, this.baselinePath, this.updateCommand, stale));

            return;
        }

        this.log(
            `Deprecation baseline: checked the ${countListed(baseline, this.run)} usages listed for the ${this.run} run.`,
        );
    }

    /**
     * Writes the used entries of this shard, for the stale check across all shards, with the baseline they are for and
     * the command that updates this run's markings.
     */
    writeShardUsedEntries(usedEntries) {
        const { shardIndex, shardCount } = this.globalConfig.shard;

        mkdirSync(this.shardUsedEntriesDirectory, { recursive: true });
        const baseline = shardBaseline(this.shardUsedEntriesDirectory, this.baselinePath);
        const file = join(
            this.shardUsedEntriesDirectory,
            shardUsedEntriesFileName(baseline, this.run, shardIndex, shardCount),
        );

        writeFileSync(
            file,
            `${JSON.stringify({ baseline, run: this.run, shardIndex, shardCount, updateCommand: this.updateCommand, usedEntries }, null, 4)}\n`,
        );
        this.log(
            `Deprecation baseline: wrote the ${usedEntries.length} used entries of shard ${shardIndex}/${shardCount} to ${file}.`,
        );
    }

    /**
     * Prints a line next to Jest's summary, the way Jest's own reporters do.
     */
    log(line) {
        process.stderr.write(`${line}\n`);
    }

    /**
     * Jest marks the run as failed when a reporter returns an error, but does not print it.
     */
    fail(message) {
        console.error(message);
        this.error = new Error(message);
    }

    getLastError() {
        return this.error;
    }
}

/**
 * Whether every spec ran. A filtered run cannot tell a stale entry from one whose spec it skipped.
 * `--changedSince` and `--lastCommit` set `onlyChanged`, and `--findRelatedTests` takes its files as `nonFlagArgs`.
 *
 * @example
 * isFullRun(globalConfig); // false for `jest src/app`
 */
function isFullRun(globalConfig) {
    return !globalConfig.shard && !isFilteredBesidesShard(globalConfig);
}

/**
 * Whether the run is one shard of a full run: `--shard` is its only filter, so all shards together ran every spec.
 *
 * @example
 * isShardOfFullRun(globalConfig); // true for `jest --shard=1/4`, false for `jest --shard=1/4 src/app`
 */
function isShardOfFullRun(globalConfig) {
    return Boolean(globalConfig.shard) && !isFilteredBesidesShard(globalConfig);
}

/**
 * Whether a filter other than `--shard` keeps specs out of the run.
 *
 * @example
 * isFilteredBesidesShard(globalConfig); // true for `jest -t renders`
 */
function isFilteredBesidesShard(globalConfig) {
    return [
        globalConfig.nonFlagArgs.length > 0,
        globalConfig.testPathPatterns.isSet(),
        globalConfig.testNamePattern,
        globalConfig.onlyChanged,
        globalConfig.onlyFailures,
        // Not in the global config: they filter the projects, or the spec files of a project.
        process.argv.some((arg) => /^--(test-?path-?ignore-?patterns|select-?projects|ignore-?projects)\b/i.test(arg)),
    ].some(Boolean);
}

/**
 * The baseline at `baselinePath` as the shards in `directory` name it: its path relative to `directory`, which stays
 * the same when CI checks the shards in another job, where the absolute paths differ. Both folders must exist.
 *
 * @example
 * shardBaseline('/shop/build/artifacts/jest', '/shop/src/Administration/Resources/app/administration/src/core/deprecation-baseline.json');
 * // '../../../src/Administration/Resources/app/administration/src/core/deprecation-baseline.json'
 */
function shardBaseline(directory, baselinePath) {
    const realBaselinePath = join(realpathSync(dirname(baselinePath)), basename(baselinePath));

    return relative(realpathSync(directory), realBaselinePath).split(sep).join('/');
}

/**
 * The file a shard of `run` writes its used entries for `baseline` (see `shardBaseline`) to. The run and a hash of the
 * baseline keep the shards of two runs or two baselines in one folder from overwriting each other.
 *
 * @example
 * shardUsedEntriesFileName('baseline.json', 'major', 1, 4);
 * // 'deprecation-baseline-used-entries-major-<8 hex digits>-1-of-4.json'
 */
function shardUsedEntriesFileName(baseline, run, shardIndex, shardCount) {
    const baselineHash = createHash('sha256').update(baseline).digest('hex').slice(0, 8);

    return `deprecation-baseline-used-entries-${run}-${baselineHash}-${shardIndex}-of-${shardCount}.json`;
}

/**
 * Whether every spec ran through: no failed test, no suite that crashed, no error of Jest itself, no interrupted
 * watch run.
 *
 * @example
 * isGreen(results); // false after a crashed suite
 */
function isGreen(results) {
    return (
        results.numFailedTests === 0 && results.numFailedTestSuites === 0 && !results.runExecError && !results.wasInterrupted
    );
}

/**
 * The composer command whose update run rewrites the markings of `run` in the platform's own baseline.
 *
 * @example
 * platformUpdateCommand('major'); // 'composer admin:unit:major'
 */
function platformUpdateCommand(run) {
    return run === 'major' ? 'composer admin:unit:major' : 'composer admin:unit';
}

/**
 * The usages the baseline lists for `run` that are missing from `usedEntries`, as `<site>: <message>`.
 *
 * @example
 * findStale({ 'old() is deprecated.': { 'sw-page': ['major'] } }, [], 'major'); // ['sw-page: old() is deprecated.']
 */
function findStale(baseline, usedEntries, run) {
    const used = new Set(usedEntries.map((entry) => JSON.stringify(entry)));

    return Object.entries(baseline).flatMap(([message, sites]) =>
        Object.entries(sites)
            .filter(([site, runs]) => runs.includes(run) && !used.has(JSON.stringify([message, site])))
            .map(([site]) => `${site}: ${message}`),
    );
}

/**
 * How many usages the baseline lists for `run`.
 *
 * @example
 * countListed({ 'old() is deprecated.': { 'sw-page': ['major'], 'sw-author': ['default'] } }, 'major'); // 1
 */
function countListed(baseline, run) {
    return Object.values(baseline).flatMap((sites) => Object.values(sites).filter((runs) => runs.includes(run))).length;
}

/**
 * The failure for the `stale` usages of `run`, which says where to remove them and which command does it.
 *
 * @example
 * staleMessage('major', 'src/core/deprecation-baseline.json', 'composer admin:unit:major', ['sw-page: old() is deprecated.']);
 * // 'The deprecation baseline lists usages no spec of the major run needs anymore. Remove "major" from them in ...'
 */
function staleMessage(run, baselinePath, updateCommand, stale) {
    return (
        `The deprecation baseline lists usages no spec of the ${run} run needs anymore. ` +
        `Remove "${run}" from them in ${baselinePath}, or run:\n` +
        `    DEPRECATION_BASELINE=update ${updateCommand}\n` +
        `Stale usages:\n${stale.join('\n')}`
    );
}

/**
 * `baseline` with `run` marked on exactly the usages in `usedEntries`, keeping the markings of the other run. A usage
 * no run marks anymore is dropped.
 *
 * @example
 * markRun({ 'old() is deprecated.': { 'sw-page': ['default'] } }, [['old() is deprecated.', 'sw-page']], 'major');
 * // { 'old() is deprecated.': { 'sw-page': ['default', 'major'] } }
 */
function markRun(baseline, usedEntries, run) {
    const marked = {};
    const mark = (message, site, markedRun) => {
        marked[message] = marked[message] ?? {};
        marked[message][site] = [...(marked[message][site] ?? []), markedRun];
    };

    Object.entries(baseline).forEach(([message, sites]) => {
        Object.entries(sites).forEach(([site, runs]) => {
            runs.filter((otherRun) => otherRun !== run).forEach((otherRun) => mark(message, site, otherRun));
        });
    });
    usedEntries.forEach(([message, site]) => mark(message, site, run));

    return sorted(marked);
}

/**
 * `baseline` with its messages, sites and runs sorted, so a rewrite diffs only where usages changed.
 *
 * @example
 * sorted({ 'b()': { 'sw-b': ['major'] }, 'a()': { 'sw-a': ['major', 'default'] } });
 * // { 'a()': { 'sw-a': ['default', 'major'] }, 'b()': { 'sw-b': ['major'] } }
 */
function sorted(baseline) {
    return Object.fromEntries(
        Object.keys(baseline)
            .sort()
            .map((message) => [
                message,
                Object.fromEntries(
                    Object.keys(baseline[message])
                        .sort()
                        .map((site) => [site, [...baseline[message][site]].sort()]),
                ),
            ]),
    );
}

module.exports = DeprecationBaselineReporter;
module.exports.findStale = findStale;
module.exports.countListed = countListed;
module.exports.staleMessage = staleMessage;
module.exports.shardBaseline = shardBaseline;
module.exports.shardUsedEntriesFileName = shardUsedEntriesFileName;
