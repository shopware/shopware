import { describe, it, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import {
    buildIssuePayload,
    groupByDomain,
    isNightlyBranch,
    parseJUnitReport,
    resolvePackageKey,
    scanReports,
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
        assert.ok(!payload.issues[0].issueBody.includes('No junit reports were produced'));
    });

    it('falls back to a single no-reports issue when no failures were parsed', () => {
        const payload = buildIssuePayload('[nightly] Nightly PHPUnit failures', [], 'https://example.invalid/run/1');

        assert.equal(payload.issues.length, 1);
        const issue = payload.issues[0];
        assert.equal(issue.issueTitle, '[nightly] Nightly PHPUnit failures: no test reports');
        assert.equal(issue.issueMarker, '<!-- nightly-phpunit-failures:no-reports -->');
        assert.equal(issue.label, null);
        assert.ok(issue.issueBody.includes('No junit reports were produced'));
        assert.ok(issue.commentBody.startsWith(issue.issueMarker));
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
    });

    after(() => {
        rmSync(reportDir, { recursive: true, force: true });
    });

    it('deduplicates failures across artifacts and counts every report', () => {
        const scan = scanReports(reportDir);

        assert.equal(scan.failures.length, 2);
        assert.equal(scan.reports, 3);
    });

    it('flags the lanes without a failing testcase, reportless ones included', () => {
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
