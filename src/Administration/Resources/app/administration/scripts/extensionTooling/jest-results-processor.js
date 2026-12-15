/**
 * @sw-package framework
 *
 * Jest `testResultsProcessor` of `admin:test-extensions`: writes the passed and
 * failed test counts and the failed tests to the file named by
 * `SW_TEST_EXTENSIONS_RESULTS_FILE`, for the counts and `--format=json`.
 * Jest's own `--outputFile` would print that temp file's path after every run.
 */

const fs = require('fs');

/** Longest failure message kept per test; a stack trace beyond it adds nothing for a report. */
const MAX_MESSAGE_LENGTH = 4000;

/**
 * @param {{ numPassedTests: number, numFailedTests: number, testResults?: Array<{ testFilePath: string,
 *     failureMessage?: string | null, testResults?: Array<{ fullName: string, status: string,
 *     failureMessages?: string[] }> }> }} results
 * @returns {object} the unchanged results, as Jest expects from a processor
 */
module.exports = (results) => {
    const failures = (results.testResults ?? []).flatMap((file) => {
        const failedTests = (file.testResults ?? []).filter((test) => test.status === 'failed');

        // A spec file that fails to load has no test results, only a failure message.
        if (failedTests.length === 0 && file.failureMessage) {
            return [{ file: file.testFilePath, message: file.failureMessage.slice(0, MAX_MESSAGE_LENGTH) }];
        }

        return failedTests.map((test) => ({
            file: file.testFilePath,
            test: test.fullName,
            message: (test.failureMessages ?? []).join('\n').slice(0, MAX_MESSAGE_LENGTH),
        }));
    });

    fs.writeFileSync(
        process.env.SW_TEST_EXTENSIONS_RESULTS_FILE,
        JSON.stringify({ numPassedTests: results.numPassedTests, numFailedTests: results.numFailedTests, failures }),
    );

    return results;
};
