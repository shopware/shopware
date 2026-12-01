/**
 * @sw-package framework
 */
import { REPORT_VERSION, ReportError, parseReport } from './report';
import type { Report } from './report';

const REPORT: Report = {
    version: REPORT_VERSION,
    checker: 'c'.repeat(40),
    base: 'b'.repeat(40),
    head: 'a'.repeat(40),
    majorFlags: ['v6.8.0.0'],
    generatedAt: '2026-12-01T10:00:00.000Z',
    findings: [
        {
            group: 'Break',
            rule: 'block_missing',
            element: 'component:sw-card/block:sw_card_title',
            states: ['current'],
            explanation: 'The block was removed.',
            at: 'src/app/sw-card.html.twig:3',
        },
    ],
};

/**
 * The compare page reads reports that the pipeline stored, maybe with an older checker. It shows only what it
 * can read safely.
 */
describe('scripts/generate-public-api/break-check/report', () => {
    /** @characterization */
    it('reads a report of this version', () => {
        expect(parseReport(JSON.parse(JSON.stringify(REPORT)))).toEqual(REPORT);
    });

    /** @characterization */
    it('refuses a report of another version', () => {
        expect(() => parseReport({ ...REPORT, version: 2 })).toThrow(
            new ReportError('The stored report has a format this page does not know.'),
        );
    });

    /** @characterization */
    it.each([
        ['a finding without an element', { findings: [{ ...REPORT.findings[0], element: undefined }] }],
        ['a finding of an unknown group', { findings: [{ ...REPORT.findings[0], group: 'Danger' }] }],
        ['a finding with markup as an object', { findings: [{ ...REPORT.findings[0], explanation: { html: '<b>' } }] }],
        ['a head that is no commit hash', { head: 'trunk' }],
        ['findings that are no list', { findings: {} }],
    ])('refuses %s', (_case, change) => {
        expect(() => parseReport({ ...REPORT, ...change })).toThrow(new ReportError('The stored report is damaged.'));
    });
});
