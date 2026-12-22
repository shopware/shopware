/**
 * @sw-package framework
 */

import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { checkShardFiles, checkShards } from './checkDeprecationBaselineShards';
import { shardUsedEntriesFileName } from './deprecationBaselineReporter';
import type { DeprecationRun } from './deprecationBaseline';

const message = 'oldFunction() is deprecated.';

const baseline = { [message]: { 'sw-author': ['default', 'major'], 'sw-page': ['default'], 'sw-card': ['major'] } };

const coreBaselinePath = 'src/core/deprecation-baseline.json';

/**
 * The used entries one shard of the platform's own default run wrote.
 *
 * @example
 * shard(1, 2, [[message, 'sw-page']]);
 */
function shard(
    shardIndex: number,
    shardCount: number,
    usedEntries: [string, string][],
    run: DeprecationRun = 'default',
    updateCommand = run === 'major' ? 'composer admin:unit:major' : 'composer admin:unit',
) {
    return { baseline: 'baseline.json', run, shardIndex, shardCount, updateCommand, usedEntries };
}

/**
 * Writes the file of `shardData` into `directory` the way the reporter names it, and returns its path.
 *
 * @example
 * writeShard(directory, shard(1, 2, [[message, 'sw-page']]));
 */
function writeShard(directory: string, shardData: ReturnType<typeof shard>): string {
    const file = join(
        directory,
        shardUsedEntriesFileName(shardData.baseline, shardData.run, shardData.shardIndex, shardData.shardCount),
    );
    writeFileSync(file, JSON.stringify(shardData));

    return file;
}

describe('test/_helper_/checkDeprecationBaselineShards', () => {
    it('passes when the shards together needed every usage listed for their run', () => {
        const result = checkShards(
            baseline,
            [
                shard(2, 2, [[message, 'sw-page']]),
                shard(1, 2, [[message, 'sw-author']]),
            ],
            coreBaselinePath,
        );

        expect(result).toEqual({
            failed: false,
            message: 'Deprecation baseline: checked the 2 usages listed for the default run across 2 shards.',
        });
    });

    it('reports a usage no shard needed', () => {
        const result = checkShards(
            baseline,
            [
                shard(1, 2, [[message, 'sw-author']]),
                shard(2, 2, []),
            ],
            coreBaselinePath,
        );

        expect(result.failed).toBe(true);
        expect(result.message).toContain('Remove "default" from them in src/core/deprecation-baseline.json');
        expect(result.message).toContain('DEPRECATION_BASELINE=update composer admin:unit\n');
        expect(result.message).toContain(`Stale usages:\nsw-page: ${message}`);
    });

    /** @characterization */
    it("names the baseline and the update command of an extension's shards", () => {
        const updateCommand = 'composer admin:test-extensions -- --only=<extension> --target=6.8';

        const result = checkShards(
            baseline,
            [shard(1, 1, [[message, 'sw-author']], 'major', updateCommand)],
            '/plugin/.shopware-admin-deprecation-baseline.json',
        );

        expect(result.message).toContain('Remove "major" from them in /plugin/.shopware-admin-deprecation-baseline.json');
        expect(result.message).toContain(`DEPRECATION_BASELINE=update ${updateCommand}\n`);
        expect(result.message).toContain(`Stale usages:\nsw-card: ${message}`);
    });

    it.each([
        ['no shard wrote its used entries', [], 'found no used entries of any shard.'],
        [
            'a shard is missing',
            [shard(1, 3, []), shard(3, 3, [])],
            'expected the shards 1, 2, 3 of 3, but got 1, 3.',
        ],
        [
            'a shard is there twice',
            [shard(1, 2, []), shard(1, 2, []), shard(2, 2, [])],
            'expected the shards 1, 2 of 2, but got 1, 1, 2.',
        ],
        [
            'the shards disagree on their count',
            [shard(1, 2, []), shard(2, 3, [])],
            'the shards belong to different runs.',
        ],
        [
            'the shards disagree on their run',
            [shard(1, 2, []), shard(2, 2, [], 'major')],
            'the shards belong to different runs.',
        ],
    ])('fails when %s', (_case, shards, reason) => {
        expect(checkShards(baseline, shards, coreBaselinePath)).toEqual({
            failed: true,
            message: `Deprecation baseline: the check across shards could not run, ${reason}`,
        });
    });

    describe('from the files of the shards', () => {
        const directory = mkdtempSync(join(tmpdir(), 'deprecation-baseline-shards-spec-'));
        const baselinePath = join(directory, 'baseline.json');

        beforeEach(() => {
            rmSync(directory, { recursive: true, force: true });
            mkdirSync(directory);
            writeFileSync(baselinePath, JSON.stringify(baseline));
        });

        afterAll(() => {
            rmSync(directory, { recursive: true, force: true });
        });

        it('reads the used entries of every shard and ignores other files', () => {
            writeShard(directory, shard(1, 2, [[message, 'sw-author']]));
            writeShard(directory, shard(2, 2, [[message, 'sw-page']]));
            writeFileSync(join(directory, 'cobertura-coverage.xml'), '<coverage/>');

            expect(checkShardFiles(directory, baselinePath).failed).toBe(false);
        });

        /**
         * Two Jest configs of one extension have a baseline each and may write their shards to the same folder.
         * @characterization
         */
        it('checks each baseline only against the shards written for it', () => {
            const otherBaselinePath = join(directory, 'other', 'baseline.json');
            mkdirSync(join(directory, 'other'));
            writeFileSync(otherBaselinePath, JSON.stringify(baseline));
            writeShard(directory, shard(1, 2, [[message, 'sw-author']]));
            writeShard(directory, shard(2, 2, [[message, 'sw-page']]));
            writeShard(directory, { ...shard(1, 2, [[message, 'sw-author']]), baseline: 'other/baseline.json' });
            writeShard(directory, { ...shard(2, 2, []), baseline: 'other/baseline.json' });

            const result = checkShardFiles(directory, baselinePath);
            const otherResult = checkShardFiles(directory, otherBaselinePath);

            expect(result).toEqual({
                failed: false,
                message: 'Deprecation baseline: checked the 2 usages listed for the default run across 2 shards.',
            });
            expect(otherResult.failed).toBe(true);
            expect(otherResult.message).toContain(`Remove "default" from them in ${otherBaselinePath}`);
            expect(otherResult.message).toContain(`Stale usages:\nsw-page: ${message}`);
        });

        /**
         * Checking only one of the runs would pass without a word about the other.
         * @characterization
         */
        it('fails when the folder holds the shards of two runs', () => {
            writeShard(directory, shard(1, 1, []));
            writeShard(
                directory,
                shard(
                    1,
                    1,
                    [
                        [message, 'sw-author'],
                        [message, 'sw-card'],
                    ],
                    'major',
                ),
            );

            const result = checkShardFiles(directory, baselinePath);

            expect(result.failed).toBe(true);
            expect(result.message).toContain('the shards belong to different runs.');
        });

        /**
         * Also the case when CI moved the files, as they name their baseline relative to their folder.
         * @characterization
         */
        it('fails when the folder holds only the shards of other baselines', () => {
            writeShard(directory, { ...shard(1, 1, [[message, 'sw-author']]), baseline: 'other/baseline.json' });

            const result = checkShardFiles(directory, baselinePath);

            expect(result).toEqual({
                failed: true,
                message:
                    'Deprecation baseline: the check across shards could not run, found no used entries of baseline.json, only of other/baseline.json. ' +
                    'These paths are relative to the folder of the files, so check them in the folder the shards wrote them to.',
            });
        });

        /**
         * An empty baseline would let a mistyped path pass every check.
         * @characterization
         */
        it('fails without the baseline instead of reading it as empty', () => {
            const missingBaselinePath = join(directory, 'missing-baseline.json');

            const result = checkShardFiles(directory, missingBaselinePath);

            expect(result.failed).toBe(true);
            expect(result.message).toContain(`could not run, found no baseline at ${missingBaselinePath}.`);
        });
    });

    describe('run as a script, as CI does', () => {
        const directory = mkdtempSync(join(tmpdir(), 'deprecation-baseline-shards-cli-spec-'));
        const baselinePath = join(directory, 'baseline.json');
        let secondShardPath: string;

        /**
         * Runs the script in a separate Node process and returns its exit code and output.
         *
         * @example
         * runScript(directory, baselinePath); // { status: 0, stdout: 'Deprecation baseline: checked ...', stderr: '' }
         */
        function runScript(...args: string[]) {
            return spawnSync(process.execPath, [require.resolve('./checkDeprecationBaselineShards'), ...args], {
                encoding: 'utf8',
            });
        }

        beforeEach(() => {
            writeFileSync(baselinePath, JSON.stringify(baseline));
            writeShard(directory, shard(1, 2, [[message, 'sw-author']]));
            secondShardPath = writeShard(directory, shard(2, 2, [[message, 'sw-page']]));
        });

        afterAll(() => {
            rmSync(directory, { recursive: true, force: true });
        });

        it('exits with 0 and prints the summary when every shard is there', () => {
            const result = runScript(directory, baselinePath);

            expect(result.status).toBe(0);
            expect(result.stdout).toBe(
                'Deprecation baseline: checked the 2 usages listed for the default run across 2 shards.\n',
            );
        });

        it('exits with 1 when a shard is missing', () => {
            rmSync(secondShardPath);

            const result = runScript(directory, baselinePath);

            expect(result.status).toBe(1);
            expect(result.stderr).toContain('expected the shards 1, 2 of 2, but got 1.');
        });

        it('exits with 1 on a stale usage', () => {
            writeShard(directory, shard(2, 2, []));

            const result = runScript(directory, baselinePath);

            expect(result.status).toBe(1);
            expect(result.stderr).toContain('Stale usages:');
        });

        it('exits with 2 without a directory', () => {
            const result = runScript();

            expect(result.status).toBe(2);
            expect(result.stderr).toContain('Usage: node checkDeprecationBaselineShards.js');
        });
    });
});
