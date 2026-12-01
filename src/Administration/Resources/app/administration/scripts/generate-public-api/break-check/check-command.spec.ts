/**
 * @sw-package framework
 */
import { WITHOUT_TITLE, cardTemplate, createExampleRepository } from '../testing/example-repository';
import type { ExampleRepository } from '../testing/example-repository';
import { CHECK_USAGE, runCheck } from './check-command';
import { parseReport } from './report';

const CHECKER = 'c'.repeat(40);
const NOW = new Date('2026-12-01T10:00:00Z');

describe('scripts/generate-public-api/break-check/check-command', () => {
    let example: ExampleRepository;
    let base: string;
    let head: string;
    const check = (...args: string[]) =>
        runCheck(args, { repository: example.repository, checker: CHECKER, now: () => NOW });

    beforeEach(() => {
        example = createExampleRepository();
        base = example.git('rev-parse', 'HEAD');
        head = example.commit('feat: remove the title', cardTemplate(WITHOUT_TITLE));
    });

    afterEach(() => {
        example.remove();
    });

    /** @characterization */
    it('prints the findings and fails on an unannounced break', () => {
        const { output, exitCode, report } = check(base, head);

        expect(output).toMatch(/^Public API check failed: 1 unannounced break\./);
        expect(exitCode).toBe(1);
        expect(report).toBeUndefined();
    });

    /**
     * The pipeline reports on pull requests before the check may block them.
     * @characterization
     */
    it('passes with an unannounced break when it only reports', () => {
        expect(check('--report-only', base, head).exitCode).toBe(0);
    });

    /**
     * The pipeline stores this report for the compare page.
     * @characterization
     */
    it('writes the report that the compare page reads', () => {
        const { report } = check('--report-only', '--json', 'report.json', 'HEAD~1', 'HEAD');

        expect(report?.file).toBe('report.json');
        expect(parseReport(JSON.parse(report?.content ?? ''))).toEqual({
            version: 1,
            checker: CHECKER,
            base,
            head,
            majorFlags: ['v6.8.0.0'],
            generatedAt: '2026-12-01T10:00:00.000Z',
            findings: [expect.objectContaining({ group: 'Break', rule: 'block_missing' })],
        });
    });

    /** @characterization */
    it.each([
        [[]],
        [['HEAD']],
        [['HEAD~1', 'HEAD', 'HEAD']],
        [['--json', 'HEAD~1', 'HEAD']],
        [['--unknown', 'HEAD~1', 'HEAD']],
    ])('prints the usage for the arguments %j', (args) => {
        expect(check(...args)).toEqual({ output: CHECK_USAGE, exitCode: 2 });
    });
});
