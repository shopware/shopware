/**
 * @sw-package framework
 * @private
 *
 * The stale check of `src/core/deprecation-baseline.json`, or of an extension's baseline, for a run that CI split into
 * shards. Each shard writes its used entries (see `deprecationBaselineReporter.js`), and this script checks the
 * baseline against all of them:
 *
 *     node test/_helper_/checkDeprecationBaselineShards.js <directory with the files of the shards> [baseline path]
 *
 * Plain CommonJS without dependencies, so CI runs it without installing the Administration.
 */
const { existsSync, readdirSync, readFileSync } = require('node:fs');
const { join } = require('node:path');
const { findStale, countListed, staleMessage, shardBaseline } = require('./deprecationBaselineReporter');

const FILE_PATTERN = /^deprecation-baseline-used-entries-(default|major)-[0-9a-f]{8}-\d+-of-\d+\.json$/;

/**
 * Checks the baseline at `baselinePath` against the used entries of all shards of one run. Returns what to print, and
 * whether the check failed: on stale usages, and on a missing, doubled or mismatched shard, since the check then
 * proves nothing.
 *
 * @param {Record<string, Record<string, string[]>>} baseline
 * @param {{ baseline: string, run: string, shardIndex: number, shardCount: number, updateCommand: string, usedEntries: [string, string][] }[]} shards
 * @param {string} baselinePath
 * @returns {{ failed: boolean, message: string }}
 * @example
 * checkShards(baseline, [shardOneOfTwo, shardTwoOfTwo], 'src/core/deprecation-baseline.json');
 * // { failed: false, message: 'Deprecation baseline: checked ...' }
 */
function checkShards(baseline, shards, baselinePath) {
    if (shards.length === 0) {
        return failure('found no used entries of any shard.');
    }

    const [{ run, shardCount, updateCommand }] = shards;

    if (shards.some((shard) => shard.run !== run || shard.shardCount !== shardCount)) {
        return failure('the shards belong to different runs.');
    }

    const indices = shards.map((shard) => shard.shardIndex).sort((a, b) => a - b);
    const expected = Array.from({ length: shardCount }, (_, index) => index + 1);

    if (indices.join() !== expected.join()) {
        return failure(`expected the shards ${expected.join(', ')} of ${shardCount}, but got ${indices.join(', ')}.`);
    }

    const stale = findStale(
        baseline,
        shards.flatMap((shard) => shard.usedEntries),
        run,
    );

    if (stale.length > 0) {
        return { failed: true, message: staleMessage(run, baselinePath, updateCommand, stale) };
    }

    return {
        failed: false,
        message: `Deprecation baseline: checked the ${countListed(baseline, run)} usages listed for the ${run} run across ${shardCount} shards.`,
    };
}

/**
 * A result for a check that could not run.
 *
 * @example
 * failure('found no used entries of any shard.');
 */
function failure(reason) {
    return { failed: true, message: `Deprecation baseline: the check across shards could not run, ${reason}` };
}

/**
 * Reads the files the shards wrote into `directory` for the baseline at `baselinePath` and checks it against them.
 * The folder may also hold the shards of other baselines, such as those of a second Jest config, which this check
 * leaves out. A missing baseline fails the check instead of counting as empty, so a mistyped path cannot pass.
 *
 * @param {string} directory
 * @param {string} baselinePath
 * @returns {{ failed: boolean, message: string }}
 * @example
 * checkShardFiles('build/artifacts/jest', 'src/core/deprecation-baseline.json');
 */
function checkShardFiles(directory, baselinePath) {
    if (!existsSync(baselinePath)) {
        return failure(
            `found no baseline at ${baselinePath}. ` +
                'A full run under DEPRECATION_BASELINE=update writes it, also when no usage needs to be listed.',
        );
    }

    const baseline = shardBaseline(directory, baselinePath);
    const shards = readdirSync(directory)
        .filter((file) => FILE_PATTERN.test(file))
        .map((file) => JSON.parse(readFileSync(join(directory, file), 'utf8')));
    const shardsOfBaseline = shards.filter((shard) => shard.baseline === baseline);

    if (shardsOfBaseline.length === 0 && shards.length > 0) {
        return failure(
            `found no used entries of ${baseline}, only of ${[...new Set(shards.map((shard) => shard.baseline))].join(', ')}. ` +
                'These paths are relative to the folder of the files, so check them in the folder the shards wrote them to.',
        );
    }

    return checkShards(JSON.parse(readFileSync(baselinePath, 'utf8')), shardsOfBaseline, baselinePath);
}

if (require.main === module) {
    const [directory, baselinePath = join(__dirname, '../../src/core/deprecation-baseline.json')] = process.argv.slice(2);

    if (!directory) {
        console.error('Usage: node checkDeprecationBaselineShards.js <directory> [baseline path]');
        process.exit(2);
    }

    const { failed, message } = checkShardFiles(directory, baselinePath);

    if (failed) {
        console.error(message);
        process.exit(1);
    }

    process.stdout.write(`${message}\n`);
}

module.exports = { checkShards, checkShardFiles };
