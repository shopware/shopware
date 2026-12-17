/**
 * @sw-package framework
 *
 * Runs the command behind `composer admin:check-public-api` on the commits of a small repository that the tests
 * create, as a pull request in GitHub Actions does.
 */
import { WITHOUT_TITLE, cardFile, cardTemplate, createExampleRepository } from '../testing/example-repository';
import type { ExampleRepository } from '../testing/example-repository';
import { CHECK_USAGE, runCheck } from './check-command';
import type { CheckResult } from './check-command';
import { parseReport } from './report';

const CHECKER = 'c'.repeat(40);
const NOW = new Date('2026-12-01T10:00:00Z');
const TITLE_REMOVED = [
    `::error file=${cardFile('sw-example-card.html.twig')},line=1,title=Public API%3A block_missing::`,
    'The block is gone',
].join('');

describe('scripts/generate-public-api/break-check/check-command', () => {
    let example: ExampleRepository;
    let base: string;
    let withoutTitle: string;
    let unchanged: string;

    function check(...args: string[]): CheckResult {
        return runCheck(args, { repository: example.repository, checker: CHECKER, now: () => NOW });
    }

    beforeEach(() => {
        example = createExampleRepository();
        base = example.git('rev-parse', 'HEAD');
        withoutTitle = example.commit('feat: remove the title', cardTemplate(WITHOUT_TITLE));
        unchanged = example.commit('docs: add a readme', { 'README.md': 'Example' });
    });

    afterEach(() => {
        example.remove();
    });

    it('prints the summary and fails on an unannounced break', () => {
        const { output, exitCode, jobSummary, report } = check(base, withoutTitle);

        expect(exitCode).toBe(1);
        expect(output).toMatch(/^Public API check failed: 1 unannounced break\.\n/);
        expect(output).not.toContain('::');
        expect(jobSummary).toBeUndefined();
        expect(report).toBeUndefined();
    });

    it('passes a change without breaks', () => {
        expect(check(withoutTitle, unchanged)).toEqual({
            output: 'Public API check passed: no breaks.\n',
            exitCode: 0,
        });
    });

    it('annotates each break on its line in the repository and adds the summary of the job', () => {
        const { output, exitCode, jobSummary } = check('--github', base, withoutTitle);

        expect(exitCode).toBe(1);
        expect(output.split('\n').filter((line) => line.startsWith('::'))).toEqual([
            expect.stringContaining(TITLE_REMOVED),
        ]);
        expect(jobSummary).toContain('```text\nPublic API check failed: 1 unannounced break.\n');
        expect(jobSummary).not.toContain('Report only');
    });

    it('only reports breaks with --report-only, as warnings', () => {
        const { output, exitCode, jobSummary } = check('--github', '--report-only', base, withoutTitle);

        expect(exitCode).toBe(0);
        expect(output).toContain(TITLE_REMOVED.replace('::error ', '::warning '));
        expect(jobSummary).toContain('Report only: unannounced breaks do not fail this check yet.');
    });

    /**
     * A failing check links the compare page, which shows each break with its fix.
     * @behavior
     * @see adr/2026-11-10-administration-public-api-snapshot.md
     */
    it('links the page with the findings in the output and in the summary of the job', () => {
        const page = 'https://public-admin-api-compare.shopware-team.workers.dev/?pr=1';
        const { output, jobSummary } = check('--github', '--details', page, base, withoutTitle);

        expect(output).toContain(`\nThe findings with their fixes: ${page}\n`);
        expect(jobSummary).toContain(`[Open the findings with their fixes](${page})`);
    });

    /**
     * @behavior
     * @see adr/2026-11-10-administration-public-api-snapshot.md
     */
    it('links no page when the change has no findings', () => {
        const { output, jobSummary } = check('--github', '--details', 'https://example.com', withoutTitle, unchanged);

        expect(output).toBe('Public API check passed: no breaks.\n');
        expect(jobSummary).not.toContain('https://example.com');
    });

    it('still fails with --report-only when it cannot read a commit', () => {
        expect(() => check('--github', '--report-only', base, 'no-such-commit')).toThrow();
    });

    /** The pipeline stores this report for the compare page. */
    it('writes the report that the compare page reads', () => {
        const { report } = check('--report-only', '--json', 'report.json', base, withoutTitle);

        expect(report?.file).toBe('report.json');
        expect(parseReport(JSON.parse(report?.content ?? ''))).toEqual({
            version: 1,
            checker: CHECKER,
            base,
            head: withoutTitle,
            majorFlags: ['v6.8.0.0'],
            generatedAt: '2026-12-01T10:00:00.000Z',
            findings: [expect.objectContaining({ group: 'Break', rule: 'block_missing' })],
        });
    });

    it.each([
        [[]],
        [['HEAD']],
        [['HEAD', 'HEAD', 'HEAD']],
        [['--json', 'HEAD', 'HEAD']],
        [['--unknown', 'HEAD', 'HEAD']],
    ])('prints the usage for the arguments %j', (args) => {
        expect(check(...args)).toEqual({ output: CHECK_USAGE, exitCode: 2 });
    });
});
