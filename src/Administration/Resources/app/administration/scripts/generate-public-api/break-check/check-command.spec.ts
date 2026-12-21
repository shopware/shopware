/**
 * @sw-package framework
 *
 * Runs the command behind `composer admin:check-public-api` on the commits of a small repository that the tests
 * create, as a pull request in GitHub Actions does.
 */
import { WITHOUT_TITLE, WITH_TITLE, cardFile, cardTemplate, createExampleRepository } from '../testing/example-repository';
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

    /**
     * A break made on purpose needs an entry with a reason in a file with a code owner.
     * @behavior
     * @see adr/2026-11-10-administration-public-api-snapshot.md
     */
    describe('accepted breaks', () => {
        const TITLE_BLOCK = 'component:sw-example-card/block:sw_example_card_title';

        function acceptedBreaks(entries: unknown): Record<string, string> {
            return { [`${example.repository.administration}/public-api-accepted-breaks.json`]: JSON.stringify(entries) };
        }

        /** @behavior */
        it('lets a break pass that the change accepts, and names the reason', () => {
            const head = example.commit('feat: remove the title on purpose', {
                ...cardTemplate(WITHOUT_TITLE),
                ...acceptedBreaks([{ rule: 'block_missing', element: TITLE_BLOCK, reason: 'Agreed in #1' }]),
            });
            const { output, exitCode } = check(base, head);

            expect(exitCode).toBe(0);
            expect(output).toMatch(/^Public API check passed: no breaks\./);
            expect(output).toContain(`Allowed (1)\n  block_missing  ${TITLE_BLOCK}  current, major\n`);
            expect(output).toContain('    Accepted: Agreed in #1\n');
        });

        /** @behavior */
        it('keeps the reason in the report that the compare page reads', () => {
            const head = example.commit('feat: remove the title on purpose', {
                ...cardTemplate(WITHOUT_TITLE),
                ...acceptedBreaks([{ rule: 'block_missing', element: TITLE_BLOCK, reason: 'Agreed in #1' }]),
            });
            const { report } = check('--json', 'report.json', base, head);

            expect(parseReport(JSON.parse(report?.content ?? '')).findings).toEqual([
                expect.objectContaining({ group: 'Allowed', rule: 'block_missing', accepted: 'Agreed in #1' }),
            ]);
        });

        /** @behavior */
        it('accepts no break with an entry that an earlier change added', () => {
            const earlier = example.commit('chore: accept a break', {
                ...cardTemplate(WITH_TITLE),
                ...acceptedBreaks([{ rule: 'block_missing', element: TITLE_BLOCK, reason: 'Agreed in #1' }]),
            });
            const head = example.commit('feat: remove the title', cardTemplate(WITHOUT_TITLE));

            expect(check(earlier, head).exitCode).toBe(1);
        });

        /**
         * The old entry on the base hid the new one, because an entry counted as added only for a new rule and element.
         * @regression
         * @see https://github.com/shopware/shopware/pull/24403
         */
        it.each([
            ['beside the old entry', ['Agreed in #1', 'Agreed in #2']],
            ['instead of the old entry', ['Agreed in #2']],
        ])('accepts a second break of the same element with a new reason %s', (_, reasons) => {
            const earlier = example.commit('feat: bring the title back', {
                ...cardTemplate(WITH_TITLE),
                ...acceptedBreaks([{ rule: 'block_missing', element: TITLE_BLOCK, reason: 'Agreed in #1' }]),
            });
            const head = example.commit('feat: remove the title again', {
                ...cardTemplate(WITHOUT_TITLE),
                ...acceptedBreaks(reasons.map((reason) => ({ rule: 'block_missing', element: TITLE_BLOCK, reason }))),
            });
            const { output, exitCode } = check(earlier, head);

            expect(exitCode).toBe(0);
            expect(output).toContain('    Accepted: Agreed in #2\n');
        });

        /** @behavior */
        it('fails on an entry that names no break of the change', () => {
            const head = example.commit('chore: accept a break', {
                ...cardTemplate(WITH_TITLE),
                ...acceptedBreaks([{ rule: 'block_missing', element: TITLE_BLOCK, reason: 'Agreed in #1' }]),
            });

            expect(() => check(base, head)).toThrow(
                `public-api-accepted-breaks.json accepts block_missing ${TITLE_BLOCK}, which the change does not break.`,
            );
        });

        /** @behavior */
        it.each([
            [{ rule: 'block_missing', element: TITLE_BLOCK }],
            [[{ rule: 'block_missing', element: TITLE_BLOCK, reason: ' ' }]],
            [[{ rule: 'block_missing', element: TITLE_BLOCK, reason: 'Agreed', label: 'accepted' }]],
        ])('fails on a file that holds %j', (entries) => {
            const head = example.commit('chore: accept a break', acceptedBreaks(entries));

            expect(() => check(base, head)).toThrow(
                'public-api-accepted-breaks.json has to be a list of entries with "rule", "element" and "reason".',
            );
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
