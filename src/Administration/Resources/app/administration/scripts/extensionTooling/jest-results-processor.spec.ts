/**
 * @sw-package framework
 *
 * The results processor of `test` writes the counts and the failed tests that
 * the text report and `--format=json` read.
 */

import fs from 'fs';
import os from 'os';
import path from 'path';

// eslint-disable-next-line @typescript-eslint/no-require-imports -- Jest loads the processor as a CommonJS file by path
const processResults = require('./jest-results-processor') as (results: unknown) => unknown;

describe('scripts/extensionTooling/jest-results-processor', () => {
    let directory: string;

    beforeEach(() => {
        directory = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-test-results-'));
        process.env.SW_TEST_EXTENSIONS_RESULTS_FILE = path.join(directory, 'results.json');
    });

    afterEach(() => {
        delete process.env.SW_TEST_EXTENSIONS_RESULTS_FILE;
        fs.rmSync(directory, { recursive: true, force: true });
    });

    it('writes the counts, the failed tests and spec files that did not load', () => {
        const results = {
            numPassedTests: 1,
            numFailedTests: 1,
            testResults: [
                {
                    testFilePath: '/dev/Probe/a.spec.ts',
                    testResults: [
                        { fullName: 'a passes', status: 'passed', failureMessages: [] },
                        { fullName: 'a fails', status: 'failed', failureMessages: ['Expected 1', 'at a.spec.ts:3'] },
                    ],
                },
                { testFilePath: '/dev/Probe/b.spec.ts', failureMessage: 'Cannot find module x', testResults: [] },
            ],
        };

        expect(processResults(results)).toBe(results);
        expect(JSON.parse(fs.readFileSync(path.join(directory, 'results.json'), 'utf8'))).toEqual({
            numPassedTests: 1,
            numFailedTests: 1,
            failures: [
                { file: '/dev/Probe/a.spec.ts', test: 'a fails', message: 'Expected 1\nat a.spec.ts:3' },
                { file: '/dev/Probe/b.spec.ts', message: 'Cannot find module x' },
            ],
        });
    });
});
