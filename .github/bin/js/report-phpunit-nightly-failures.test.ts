import { describe, it, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import {
    buildIssuePayload,
    groupByDomain,
    jestAppRoot,
    parseJestJUnitReport,
    isNightlyBranch,
    parseJobPrefixes,
    parseJUnitReport,
    parsePlaywrightReport,
    readDownstreamFailures,
    resolvePackageKey,
    scanReports,
    selectFailedDownstreamJobs,
} from './report-phpunit-nightly-failures.ts';

const JUNIT_FIXTURE = `<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="integration" tests="4" failures="1" errors="1">
    <testcase name="testPasses" class="Shopware\\Tests\\Integration\\Core\\Checkout\\CartTest" file="/home/runner/work/shopware/shopware/tests/integration/Core/Checkout/CartTest.php"/>
    <testcase name="testFails" class="Shopware\\Tests\\Integration\\Core\\Checkout\\CartTest" file="/home/runner/work/shopware/shopware/tests/integration/Core/Checkout/CartTest.php">
      <failure type="PHPUnit\\Framework\\ExpectationFailedException">Shopware\\Tests\\Integration\\Core\\Checkout\\CartTest::testFails
Failed asserting that &quot;a&quot; is identical to &quot;b&quot;.

/home/runner/work/shopware/shopware/tests/integration/Core/Checkout/CartTest.php:42</failure>
    </testcase>
    <testcase name="testErrors with data set &quot;first&quot;" class="Shopware\\Tests\\Integration\\Storefront\\ThemeTest" file="/home/runner/work/shopware/shopware/tests/integration/Storefront/ThemeTest.php">
      <error type="RuntimeException">Shopware\\Tests\\Integration\\Storefront\\ThemeTest::testErrors with data set "first"
Table 'root_test.theme' doesn't exist</error>
    </testcase>
    <testcase name="testSkipped" class="Shopware\\Tests\\Integration\\Core\\Checkout\\CartTest" file="/home/runner/work/shopware/shopware/tests/integration/Core/Checkout/CartTest.php">
      <skipped/>
    </testcase>
  </testsuite>
</testsuites>
`;

describe('parseJUnitReport', () => {
    it('extracts only failing and erroring testcases', () => {
        const failures = parseJUnitReport(JUNIT_FIXTURE);

        assert.equal(failures.length, 2);
        assert.deepEqual(
            failures.map((failure) => failure.testName),
            ['testFails', 'testErrors with data set "first"'],
        );
    });

    it('reduces runner paths to repo-relative paths', () => {
        const failures = parseJUnitReport(JUNIT_FIXTURE);

        assert.equal(failures[0].file, 'tests/integration/Core/Checkout/CartTest.php');
    });

    it('captures the first message line after the test identifier', () => {
        const failures = parseJUnitReport(JUNIT_FIXTURE);

        assert.equal(failures[0].message, 'Failed asserting that "a" is identical to "b".');
        assert.equal(failures[1].message, "Table 'root_test.theme' doesn't exist");
    });
});

describe('resolvePackageKey', () => {
    let repoRoot: string;

    before(() => {
        repoRoot = mkdtempSync(join(tmpdir(), 'nightly-report-'));

        mkdirSync(join(repoRoot, 'tests/integration/Core/Checkout'), { recursive: true });
        writeFileSync(
            join(repoRoot, 'tests/integration/Core/Checkout/CartTest.php'),
            "<?php\n#[Package('checkout')]\nclass CartTest {}\n",
        );

        // Marker-less test whose mirrored src/ directory has a dominant package.
        mkdirSync(join(repoRoot, 'tests/integration/Core/Content/Product'), { recursive: true });
        writeFileSync(
            join(repoRoot, 'tests/integration/Core/Content/Product/ProductTest.php'),
            '<?php\nclass ProductTest {}\n',
        );
        mkdirSync(join(repoRoot, 'src/Core/Content/Product'), { recursive: true });
        writeFileSync(
            join(repoRoot, 'src/Core/Content/Product/Product.php'),
            "<?php\n#[Package('inventory')]\nclass Product {}\n",
        );
        writeFileSync(
            join(repoRoot, 'src/Core/Content/Product/ProductDefinition.php'),
            "<?php\n#[Package('inventory')]\nclass ProductDefinition {}\n",
        );
        writeFileSync(
            join(repoRoot, 'src/Core/Content/Product/ProductException.php'),
            "<?php\n#[Package('framework')]\nclass ProductException {}\n",
        );
    });

    after(() => {
        rmSync(repoRoot, { recursive: true, force: true });
    });

    it('reads the marker from the test file itself', () => {
        assert.equal(resolvePackageKey('tests/integration/Core/Checkout/CartTest.php', repoRoot), 'checkout');
    });

    it('falls back to the dominant package of the mirrored src directory', () => {
        assert.equal(resolvePackageKey('tests/integration/Core/Content/Product/ProductTest.php', repoRoot), 'inventory');
    });

    it('maps migration tests to the bundle Migration directory', () => {
        mkdirSync(join(repoRoot, 'tests/migration/Core/V6_8'), { recursive: true });
        writeFileSync(join(repoRoot, 'tests/migration/Core/V6_8/Migration1Test.php'), '<?php\nclass Migration1Test {}\n');
        mkdirSync(join(repoRoot, 'src/Core/Migration/V6_8'), { recursive: true });
        writeFileSync(
            join(repoRoot, 'src/Core/Migration/V6_8/Migration1.php'),
            "<?php\n#[Package('framework')]\nclass Migration1 {}\n",
        );

        assert.equal(resolvePackageKey('tests/migration/Core/V6_8/Migration1Test.php', repoRoot), 'framework');
    });

    it('returns null when nothing resolves', () => {
        assert.equal(resolvePackageKey('tests/integration/Nowhere/MissingTest.php', repoRoot), null);
        assert.equal(resolvePackageKey('', repoRoot), null);
    });
});

describe('groupByDomain / buildIssuePayload', () => {
    const failedTest = (className: string, testName: string) => ({
        className,
        testName,
        file: '',
        message: 'boom',
    });

    it('groups unresolvable tests under a manual-routing bucket', () => {
        const groups = groupByDomain([failedTest('Shopware\\Tests\\Integration\\A', 'testA')], '/nonexistent');

        assert.equal(groups.length, 1);
        assert.equal(groups[0].label, 'needs manual routing');
    });

    it('builds one flat issue per group with its own marker and capped test list', () => {
        const tests = Array.from({ length: 45 }, (_, index) =>
            failedTest('Shopware\\Tests\\Integration\\Core\\FooTest', `testCase${String(index).padStart(2, '0')}`),
        );
        const payload = buildIssuePayload(
            '[nightly] Nightly Major PHPUnit failures',
            groupByDomain(tests, '/nonexistent'),
            'https://example.invalid/run/1',
        );

        assert.equal(payload.issues.length, 1);
        const issue = payload.issues[0];
        assert.equal(issue.issueTitle, '[nightly] Nightly Major PHPUnit failures: needs manual routing');
        assert.equal(issue.issueMarker, '<!-- nightly-phpunit-failures:needs-manual-routing -->');
        assert.equal(issue.label, null);
        assert.ok(issue.issueBody.includes('`Integration\\Core\\FooTest::testCase00`: boom'));
        assert.ok(issue.issueBody.includes('…and 5 more'));
        assert.ok(issue.issueBody.includes('<summary>Failing tests: 45</summary>'));
        assert.ok(issue.issueBody.includes('</details>'));
        assert.ok(issue.commentBody.includes('<summary>Failing tests: 45</summary>'));
        assert.ok(!issue.issueBody.includes('testCase44'));
        assert.ok(!issue.issueBody.includes('—'));
        assert.ok(issue.issueBody.includes('deep-triage pass'));
        assert.ok(issue.commentBody.startsWith(issue.issueMarker));
    });

    it('carries the domain label for routable groups', () => {
        const group = {
            label: 'domain/checkout',
            packageKeys: new Set(['checkout']),
            tests: [failedTest('Shopware\\Tests\\Integration\\Core\\Checkout\\CartTest', 'testFails')],
        };
        const payload = buildIssuePayload('[nightly] Nightly PHPUnit failures', [group], 'https://example.invalid/run/1');

        assert.equal(payload.issues[0].label, 'domain/checkout');
        assert.equal(payload.issues[0].issueTitle, '[nightly] Nightly PHPUnit failures: domain/checkout');
        assert.equal(payload.issues[0].issueMarker, '<!-- nightly-phpunit-failures:domain/checkout -->');
    });

    it('appends a silent-lane issue for red lanes whose reports carry no failing test', () => {
        const group = {
            label: 'domain/checkout',
            packageKeys: new Set(['checkout']),
            tests: [failedTest('Shopware\\Tests\\Integration\\Core\\Checkout\\CartTest', 'testFails')],
        };
        const payload = buildIssuePayload('[nightly] Nightly PHPUnit failures', [group], 'https://example.invalid/run/1', [
            'junit-phpunit-blue-green-66-67',
        ]);

        assert.equal(payload.issues.length, 2);
        const silent = payload.issues[1];
        assert.equal(silent.issueTitle, '[nightly] Nightly PHPUnit failures: failed lane without test failures');
        assert.equal(silent.issueMarker, '<!-- nightly-phpunit-failures:failed-lane-without-test-failures -->');
        assert.equal(silent.label, null);
        assert.ok(silent.issueBody.includes('`junit-phpunit-blue-green-66-67`'));
        assert.ok(silent.issueBody.includes('runner-level error'));
        assert.ok(silent.commentBody.startsWith(silent.issueMarker));
    });

    it('reports only the silent lanes when every parsed report is clean', () => {
        const payload = buildIssuePayload('[nightly] Nightly PHPUnit failures', [], 'https://example.invalid/run/1', [
            'junit-phpunit-blue-green-66-67',
        ]);

        assert.equal(payload.issues.length, 1);
        assert.equal(payload.issues[0].issueTitle, '[nightly] Nightly PHPUnit failures: failed lane without test failures');
        assert.ok(!payload.issues[0].issueBody.includes('No test reports were produced'));
    });

    it('falls back to a single no-reports issue when no failures were parsed', () => {
        const payload = buildIssuePayload('[nightly] Nightly PHPUnit failures', [], 'https://example.invalid/run/1');

        assert.equal(payload.issues.length, 1);
        const issue = payload.issues[0];
        assert.equal(issue.issueTitle, '[nightly] Nightly PHPUnit failures: no test reports');
        assert.equal(issue.issueMarker, '<!-- nightly-phpunit-failures:no-reports -->');
        assert.equal(issue.label, null);
        assert.ok(issue.issueBody.includes('No test reports were produced'));
        assert.ok(issue.commentBody.startsWith(issue.issueMarker));
    });
});
const JEST_JUNIT_FIXTURE = `<?xml version="1.0" encoding="UTF-8"?>
<testsuites name="Shopware 6 Unit Tests" tests="3" failures="1" errors="0">
  <testsuite name="src/app/component/form/sw-field" errors="0" failures="1" skipped="0" tests="3">
    <testcase classname="src/app/component/form/sw-field renders the label" name="src/app/component/form/sw-field renders the label" time="0.1">
    </testcase>
    <testcase classname="src/app/component/form/sw-field emits the change event" name="src/app/component/form/sw-field emits the change event" time="0.2">
      <failure>TypeError: wrapper.vm.emit is not a function
    at Object.&lt;anonymous&gt; (/home/runner/work/shopware/shopware/src/Administration/Resources/app/administration/src/app/component/form/sw-field.spec.js:42:5)</failure>
    </testcase>
    <testcase classname="src/app/component/form/sw-field is accessible" name="src/app/component/form/sw-field is accessible" time="0.1">
    </testcase>
  </testsuite>
</testsuites>
`;

describe('parseJestJUnitReport', () => {
    it('extracts only failing testcases and strips the suite prefix from the name', () => {
        const failures = parseJestJUnitReport(JEST_JUNIT_FIXTURE, 'src/Administration/Resources/app/administration');

        assert.equal(failures.length, 1);
        assert.equal(failures[0].className, 'src/app/component/form/sw-field');
        assert.equal(failures[0].testName, 'emits the change event');
        assert.equal(failures[0].message, 'TypeError: wrapper.vm.emit is not a function');
    });

    it('recovers the spec file from the failure stack trace', () => {
        const failures = parseJestJUnitReport(JEST_JUNIT_FIXTURE, 'src/Administration/Resources/app/administration');

        assert.equal(
            failures[0].file,
            'src/Administration/Resources/app/administration/src/app/component/form/sw-field.spec.js',
        );
    });

    it('falls back to the component directory when no stack trace names the spec', () => {
        const fixture = `<testsuites><testsuite name="src/app/component/form/sw-field" tests="1" failures="1">
      <testcase name="src/app/component/form/sw-field breaks" classname="src/app/component/form/sw-field breaks">
        <failure>Expected true, received false</failure>
      </testcase>
    </testsuite></testsuites>`;
        const failures = parseJestJUnitReport(fixture, 'src/Administration/Resources/app/administration');

        assert.equal(failures[0].file, 'src/Administration/Resources/app/administration/src/app/component/form/sw-field');
    });
});

describe('jestAppRoot', () => {
    it('maps jest artifacts to their app and leaves phpunit reports alone', () => {
        assert.equal(
            jestAppRoot('/tmp/junit-reports/jest-admin-major-results/administration.junit.xml'),
            'src/Administration/Resources/app/administration',
        );
        assert.equal(
            jestAppRoot('/tmp/junit-reports/jest-storefront-results/storefront.junit.xml'),
            'src/Storefront/Resources/app/storefront',
        );
        assert.equal(jestAppRoot('/tmp/junit-reports/junit-phpunit-unit/junit.xml'), null);
    });
});

describe('resolvePackageKey for jest component directories', () => {
    let repoRoot: string;

    before(() => {
        repoRoot = mkdtempSync(join(tmpdir(), 'nightly-report-jest-'));

        const component = 'src/Administration/Resources/app/administration/src/app/component/form/sw-field';
        mkdirSync(join(repoRoot, component), { recursive: true });
        writeFileSync(join(repoRoot, component, 'index.js'), '/**\n * @sw-package framework\n */\nexport default {};\n');
        writeFileSync(
            join(repoRoot, component, 'sw-field.spec.js'),
            "/**\n * @sw-package framework\n */\ndescribe('sw-field', () => {});\n",
        );
    });

    after(() => {
        rmSync(repoRoot, { recursive: true, force: true });
    });

    it('reads the dominant @sw-package marker of the component directory', () => {
        assert.equal(
            resolvePackageKey('src/Administration/Resources/app/administration/src/app/component/form/sw-field', repoRoot),
            'framework',
        );
    });

    it('routes a marker-less suite to manual routing', () => {
        const groups = groupByDomain(
            [{ className: 'eslint-rules/foo', testName: 'fails', file: '', message: 'boom' }],
            repoRoot,
        );

        assert.equal(groups.length, 1);
        assert.equal(groups[0].label, 'needs manual routing');
    });
});

describe('scanReports', () => {
    let reportDir: string;

    const CLEAN_JUNIT = `<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="blue-green" tests="2" failures="0" errors="0">
    <testcase name="testPasses" class="Shopware\\Tests\\Integration\\Core\\Checkout\\CartTest"/>
    <testcase name="testAlsoPasses" class="Shopware\\Tests\\Integration\\Core\\Checkout\\CartTest"/>
  </testsuite>
</testsuites>
`;

    const CLEAN_JEST = `<?xml version="1.0" encoding="UTF-8"?>
<testsuites name="Shopware 6 Unit Tests" tests="1" failures="0" errors="0">
  <testsuite name="src/app/component/form/sw-field" errors="0" failures="0" tests="1">
    <testcase classname="src/app/component/form/sw-field renders" name="src/app/component/form/sw-field renders" time="0.1">
    </testcase>
  </testsuite>
</testsuites>
`;

    before(() => {
        reportDir = mkdtempSync(join(tmpdir(), 'nightly-scan-'));

        mkdirSync(join(reportDir, 'junit-phpunit-blue-green-66-67'));
        writeFileSync(join(reportDir, 'junit-phpunit-blue-green-66-67/junit.xml'), CLEAN_JUNIT);

        mkdirSync(join(reportDir, 'junit-phpunit-died-before-reporting'));

        mkdirSync(join(reportDir, 'junit-phpunit-0'));
        writeFileSync(join(reportDir, 'junit-phpunit-0/junit.xml'), JUNIT_FIXTURE);

        // the same failures again: deduplicated globally, but the lane is not silent
        mkdirSync(join(reportDir, 'junit-phpunit-1'));
        writeFileSync(join(reportDir, 'junit-phpunit-1/junit.xml'), JUNIT_FIXTURE);

        // clean jest artifacts are uploaded regardless of lane status and stay unflagged
        mkdirSync(join(reportDir, 'jest-admin-results'));
        writeFileSync(join(reportDir, 'jest-admin-results/admin.junit.xml'), CLEAN_JEST);
    });

    after(() => {
        rmSync(reportDir, { recursive: true, force: true });
    });

    it('deduplicates failures across artifacts and counts every report', () => {
        const scan = scanReports(reportDir);

        assert.equal(scan.failures.length, 2);
        assert.equal(scan.reports, 4);
    });

    it('flags only junit-phpunit lanes without a failing testcase, reportless ones included', () => {
        const scan = scanReports(reportDir);

        assert.deepEqual(scan.silentLanes, ['junit-phpunit-blue-green-66-67', 'junit-phpunit-died-before-reporting']);
    });
});

describe('isNightlyBranch', () => {
    it('accepts trunk and the maintenance branch shapes of release-gate.yml', () => {
        assert.equal(isNightlyBranch('trunk'), true);
        assert.equal(isNightlyBranch('6.6.x'), true);
        assert.equal(isNightlyBranch('6.7.11.x'), true);
    });

    it('rejects every other branch, .x-suffixed backport branches included', () => {
        assert.equal(isNightlyBranch('12753/allow-vtt-files-backport-6.6.x'), false);
        assert.equal(isNightlyBranch('fix-backport-6.6.x'), false);
        assert.equal(isNightlyBranch('6.7.0.0'), false);
        assert.equal(isNightlyBranch('trunk-test'), false);
        assert.equal(isNightlyBranch(''), false);
    });
});

// Shape and messages as written by the Playwright JSON reporter (1.62), reduced to the fields that are read.
const PLAYWRIGHT_ROOT_DIR = '/home/runner/work/shopware/shopware/tests/acceptance/tests';

function playwrightReport(rootDir = PLAYWRIGHT_ROOT_DIR): string {
    return JSON.stringify({
        config: { rootDir },
        suites: [
            {
                title: 'Checkout/Sample.spec.ts',
                file: 'Checkout/Sample.spec.ts',
                specs: [],
                suites: [
                    {
                        title: 'Checkout sample',
                        file: 'Checkout/Sample.spec.ts',
                        specs: [
                            {
                                title: 'always fails',
                                file: 'Checkout/Sample.spec.ts',
                                tests: [
                                    {
                                        status: 'unexpected',
                                        results: [
                                            {
                                                status: 'failed',
                                                error: {
                                                    message:
                                                        'Error: the value should match\n\n\u001b[2mexpect(\u001b[22m\u001b[31mreceived\u001b[39m\u001b[2m).\u001b[22mtoBe\u001b[2m(\u001b[22m\u001b[32mexpected\u001b[39m\u001b[2m) // Object.is equality\u001b[22m',
                                                },
                                            },
                                            { status: 'failed', error: { message: 'Error: the value should match' } },
                                        ],
                                    },
                                ],
                            },
                            {
                                title: 'passes on retry',
                                file: 'Checkout/Sample.spec.ts',
                                tests: [
                                    {
                                        status: 'flaky',
                                        results: [
                                            {
                                                status: 'failed',
                                                error: {
                                                    message:
                                                        'Error: \u001b[2mexpect(\u001b[22m\u001b[31mreceived\u001b[39m\u001b[2m)\u001b[22m',
                                                },
                                            },
                                            { status: 'passed' },
                                        ],
                                    },
                                ],
                            },
                            {
                                title: 'passes',
                                file: 'Checkout/Sample.spec.ts',
                                tests: [{ status: 'expected', results: [{ status: 'passed' }] }],
                            },
                            {
                                title: 'skipped',
                                file: 'Checkout/Sample.spec.ts',
                                tests: [{ status: 'skipped', results: [] }],
                            },
                        ],
                    },
                ],
            },
        ],
        errors: [],
    });
}

describe('parsePlaywrightReport', () => {
    it('reports only the tests that failed on every attempt', () => {
        assert.deepEqual(parsePlaywrightReport(playwrightReport()), [
            {
                className: 'tests/acceptance/tests/Checkout/Sample.spec.ts',
                testName: 'Checkout sample › always fails',
                file: 'tests/acceptance/tests/Checkout/Sample.spec.ts',
                message: 'Error: the value should match',
            },
        ]);
    });

    it('removes the colour sequences from a message whose first line carries them', () => {
        const report = JSON.parse(playwrightReport()) as {
            suites: Array<{ suites: Array<{ specs: Array<{ tests: Array<{ status: string }> }> }> }>;
        };
        report.suites[0].suites[0].specs[1].tests[0].status = 'unexpected';

        const failures = parsePlaywrightReport(JSON.stringify(report));

        assert.equal(failures[1].testName, 'Checkout sample › passes on retry');
        assert.equal(failures[1].message, 'Error: expect(received)');
    });

    it('resolves the spec path of the update lanes, which check the suite out in a subdirectory', () => {
        const failures = parsePlaywrightReport(
            playwrightReport('/home/runner/work/shopware/shopware/new-shopware/tests/acceptance/tests'),
        );

        assert.equal(failures[0].file, 'tests/acceptance/tests/Checkout/Sample.spec.ts');
    });

    it('reads a truncated file as a report without failures', () => {
        assert.deepEqual(parsePlaywrightReport(playwrightReport().slice(0, 200)), []);
    });
});

describe('acceptance routing', () => {
    let repoRoot: string;

    before(() => {
        repoRoot = mkdtempSync(join(tmpdir(), 'nightly-acceptance-'));
        mkdirSync(join(repoRoot, 'tests/acceptance/tests/Checkout'), { recursive: true });
        writeFileSync(
            join(repoRoot, 'tests/acceptance/tests/Checkout/Marked.spec.ts'),
            '/**\n * @sw-package checkout\n */\n',
        );
        writeFileSync(
            join(repoRoot, 'tests/acceptance/tests/Checkout/Sample.spec.ts'),
            "import { test } from '@playwright/test';\n",
        );
    });

    after(() => {
        rmSync(repoRoot, { recursive: true, force: true });
    });

    const failure = (file: string): { className: string; testName: string; file: string; message: string } => ({
        className: file,
        testName: 'a test',
        file,
        message: '',
    });

    it('routes a spec by its own marker', () => {
        const groups = groupByDomain([failure('tests/acceptance/tests/Checkout/Marked.spec.ts')], repoRoot);

        assert.deepEqual(
            groups.map((group) => group.label),
            ['domain/checkout'],
        );
    });

    it('routes a spec without a marker to quality-ops, whatever its neighbours carry', () => {
        const groups = groupByDomain([failure('tests/acceptance/tests/Checkout/Sample.spec.ts')], repoRoot);

        assert.deepEqual(
            groups.map((group) => group.label),
            ['domain/quality-ops'],
        );

        const payload = buildIssuePayload('[nightly] Nightly test failures', groups, 'https://example.test/run/1');
        assert.equal(payload.issues[0].label, 'domain/quality-ops');
        assert.match(payload.issues[0].issueBody, /- `tests\/acceptance\/tests\/Checkout\/Sample\.spec\.ts::a test`/);
    });
});

describe('scanReports for acceptance lanes', () => {
    let reportDir: string;

    before(() => {
        reportDir = mkdtempSync(join(tmpdir(), 'nightly-acceptance-scan-'));

        mkdirSync(join(reportDir, 'acceptance-results-Platform-1-php8.4'));
        writeFileSync(join(reportDir, 'acceptance-results-Platform-1-php8.4/lane.txt'), 'Platform 1\n');
        writeFileSync(join(reportDir, 'acceptance-results-Platform-1-php8.4/results.json'), playwrightReport());

        // failed before the tests: the lane marker is the only file
        mkdirSync(join(reportDir, 'acceptance-results-Install-1-php8.4'));
        writeFileSync(join(reportDir, 'acceptance-results-Install-1-php8.4/lane.txt'), 'Install 1\n');

        // every test passed, a later step failed
        mkdirSync(join(reportDir, 'acceptance-results-update-latest'));
        writeFileSync(
            join(reportDir, 'acceptance-results-update-latest/post-update.json'),
            JSON.stringify({ config: { rootDir: PLAYWRIGHT_ROOT_DIR }, suites: [], errors: [] }),
        );
    });

    after(() => {
        rmSync(reportDir, { recursive: true, force: true });
    });

    it('collects the failing tests of the result files', () => {
        const scan = scanReports(reportDir);

        assert.deepEqual(
            scan.failures.map((failure) => failure.testName),
            ['Checkout sample › always fails'],
        );
        assert.equal(scan.reports, 2);
    });

    it('flags a failed lane without a failing test, with or without a result file', () => {
        assert.deepEqual(scanReports(reportDir).silentLanes, [
            'acceptance-results-Install-1-php8.4',
            'acceptance-results-update-latest',
        ]);
    });
});

describe('downstream jobs', () => {
    const JOBS = [
        { id: 11, name: 'downstream / Rufus', conclusion: 'success' },
        { id: 12, name: 'downstream / Commercial', conclusion: 'failure' },
        { id: 13, name: 'acceptance / acceptance (Platform, 8.4, 1, 3, false)', conclusion: 'failure' },
        { id: 14, name: 'downstream / downstream-check', conclusion: 'failure' },
        { id: 15, name: 'downstream / Downstream Mergeability Check', conclusion: 'skipped' },
    ];
    const RUN_URL = 'https://github.com/shopware/shopware/actions/runs/1';

    it('reads one job name prefix per line', () => {
        assert.deepEqual(parseJobPrefixes('downstream / \n\n  Commercial (major)\n'), [
            'downstream /',
            'Commercial (major)',
        ]);
        assert.deepEqual(parseJobPrefixes(''), []);
    });

    it('selects the failed jobs of the given prefixes only', () => {
        assert.deepEqual(
            selectFailedDownstreamJobs(JOBS, ['downstream /']).map((job) => job.name),
            ['downstream / Commercial', 'downstream / downstream-check'],
        );
    });

    it('does not ask for the jobs of a run without downstream jobs', async () => {
        const downstream = await readDownstreamFailures([], () => assert.fail('the job list must not be requested'));

        assert.deepEqual(downstream, { jobs: [] });
    });

    it('lists the failed downstream jobs in an issue of their own, next to the test failures', async () => {
        const downstream = await readDownstreamFailures(['downstream /'], () => Promise.resolve(JOBS));
        const payload = buildIssuePayload('[nightly] Nightly test failures', [], RUN_URL, [], downstream);

        assert.equal(payload.issues.length, 1);
        assert.equal(payload.issues[0].issueTitle, '[nightly] Nightly test failures: downstream');
        assert.equal(payload.issues[0].label, null);
        assert.ok(payload.issues[0].issueBody.includes('<!-- nightly-phpunit-failures:downstream -->'));
        assert.ok(payload.issues[0].issueBody.includes(`- [downstream / Commercial](${RUN_URL}/job/12)`));
        assert.ok(!payload.issues[0].issueBody.includes('Rufus'));
    });

    it('files no downstream issue when every downstream job passed', async () => {
        const downstream = await readDownstreamFailures(['downstream / Rufus'], () => Promise.resolve(JOBS));
        const payload = buildIssuePayload('[nightly] Nightly test failures', [], RUN_URL, [], downstream);

        assert.deepEqual(
            payload.issues.map((issue) => issue.issueTitle),
            ['[nightly] Nightly test failures: no test reports'],
        );
    });

    it('reports an unreadable job list instead of dropping the downstream state', async () => {
        const downstream = await readDownstreamFailures(['downstream /'], () => Promise.reject(new Error('502')));
        const payload = buildIssuePayload('[nightly] Nightly test failures', [], RUN_URL, [], downstream);

        assert.deepEqual(downstream, { jobs: null });
        assert.equal(payload.issues.length, 1);
        assert.match(payload.issues[0].issueBody, /job list of the run could not be read/);
    });
});
