/**
 * @sw-package framework
 *
 * The page with the pointers and reports that the pipeline stored, and the detail of a break.
 */
import type { HttpResponse } from '../../http';
import { BASE_COMMIT, HEAD_COMMIT, PULL_REQUEST, REPOSITORY } from '../../testing/fixture-github';
import { respond } from '../../testing/http-response';
import {
    API,
    RUN_URL,
    OLDER_HEAD,
    CHECKER,
    REPORT_PATH,
    STORED_REPORT,
    stored,
    pointer,
    open,
    minutesAfterStoring,
} from './page';

describe('scripts/generate-public-api/compare-page/view/compare-page with the reports of the pipeline', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    /** @characterization */
    it('shows the stored report of a pull request without loading its files', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, {
            store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) },
        });

        await page.finished();

        expect(page.summary()).toMatch(/^2 breaks in/);
        expect(page.origin()).toBe(
            `Report of the pipeline from Tue, 01 Dec 2026 10:00:00 GMT: compared ${BASE_COMMIT.slice(0, 12)} with ${HEAD_COMMIT.slice(0, 12)}, checked with ${CHECKER.slice(0, 12)}.`,
        );
        expect(page.raw()).toEqual([]);
        expect(page.requests.filter((url) => url.startsWith(API))).toEqual([`${API}/pulls/${PULL_REQUEST}`]);
    });

    /** @characterization */
    it('shows what changed for a break, as text, with a link to its line', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, {
            store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) },
        });

        await page.finished();
        await page.wrapper.find('.tree__row.is--unit').trigger('click');
        await page.wrapper.find('.tree__entry[data-group="Break"]').trigger('click');

        expect(page.wrapper.find('.detail__title').text()).not.toBe('');
        expect(page.wrapper.find('.detail').text()).toContain('<img src=x onerror=alert(1)>');
        expect(page.wrapper.find('.detail img').exists()).toBe(false);
        expect(page.wrapper.find('.detail').text()).toContain('What changed');
    });

    /** @characterization */
    it('sets the names in the texts of a break as code, apart from the words around them', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, {
            store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) },
        });
        const codeIn = (selector: string): string[] =>
            page.wrapper.findAll(`${selector} code`).map((code) => code.text().replace(/\s+/g, ' '));

        await page.finished();
        await page.wrapper.find('.tree__row.is--unit').trigger('click');
        await page.wrapper.find('.tree__entry[data-group="Break"]').trigger('click');

        expect(codeIn('.detail__title')).toEqual([
            expect.stringMatching(/^sw_example_state_card_\w+$/),
            expect.stringMatching(/^sw_example_state_card_\w+$/),
        ]);
        expect(codeIn('.detail__explanation')).toEqual(
            expect.arrayContaining(['sw_example_state_card_state', '{% parent %}']),
        );
        expect(page.wrapper.find('.detail__explanation').text()).toContain('so plugin overrides of');

        const fixTab = page.wrapper.findAll('.mt-tabs__item').find((tab) => tab.text() === 'Hint');

        expect(fixTab).toBeDefined();
        await fixTab!.trigger('click');

        expect(codeIn('.fix-text')).toEqual(expect.arrayContaining(['sw_example_state_card_state', 'v6.8.0.0']));
    });

    /** @characterization */
    it('puts the opened break and its tab into the address, so a link opens them again', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, {
            store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) },
        });

        await page.finished();
        await page.wrapper.find('.tree__row.is--unit').trigger('click');
        await page.wrapper.find('.tree__entry[data-group="Break"]').trigger('click');

        const fixTab = page.wrapper.findAll('.mt-tabs__item').find((tab) => tab.text() === 'Hint');

        expect(fixTab).toBeDefined();
        await fixTab!.trigger('click');

        const address = new URLSearchParams(page.addresses.at(-1));

        expect(Object.fromEntries(address)).toEqual({
            pr: String(PULL_REQUEST),
            unit: 'component:sw-example-state-card',
            entry: 'Break|block_moved_parent',
            tab: 'fix',
        });

        const again = open(`?${address.toString()}`, {
            store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) },
        });

        await again.finished();

        expect(again.wrapper.find('.detail__title').text()).toBe(page.wrapper.find('.detail__title').text());
        expect(again.wrapper.find('.mt-tabs__item--active').text()).toBe('Hint');
        expect(again.wrapper.find('.fix-text').exists()).toBe(true);
    });

    /**
     * The tab showed the code as the fix would leave it. That code was wrong whenever the change needed more than
     * bringing back the lines it removed, as for a block that moved twice or a prop that also changed its type.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('gives the fix as a hint without code, and copies only its marker', async () => {
        const writeText = jest.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
        const page = open(
            `?pr=${PULL_REQUEST}&unit=component:sw-example-state-card&entry=Break|block_moved_parent&tab=fix`,
            { store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) } },
        );

        await page.finished();

        expect(page.wrapper.find('.mt-tabs__item--active').text()).toBe('Hint');
        expect(page.wrapper.find('.detail .code-diff').exists()).toBe(false);

        await page.wrapper.find('.fix-text__copy').trigger('click');

        expect(writeText).toHaveBeenCalledWith(expect.stringMatching(/^\{# @bc-change .+ #\}$/));
    });

    /** @characterization */
    it('links the file of the changed code to its first change in the diff of the two commits on GitHub', async () => {
        const page = open(
            `?pr=${PULL_REQUEST}&unit=component:sw-example-state-card&entry=Break|block_moved_parent&tab=changed`,
            { store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) } },
        );

        await page.finished();

        expect(page.wrapper.find('.detail .code-diff__file a').attributes('href')).toBe(
            `https://github.com/${REPOSITORY}/compare/${BASE_COMMIT}..${HEAD_COMMIT}#diff-9262931b867b673a339a9e65c9c54320873a87bdaf8fd0eae1288b3a7f0b5965L45`,
        );
    });

    /** @characterization */
    it('shows the first tab of an entry when the address names a tab it does not have', async () => {
        const page = open(
            `?pr=${PULL_REQUEST}&unit=component:sw-example-state-card&entry=Break|block_moved_parent&tab=nothing`,
            { store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) } },
        );

        await page.finished();

        expect(page.wrapper.find('.detail .code-diff').exists()).toBe(true);
        expect(page.wrapper.find('.fix-text').exists()).toBe(false);
    });

    /** @characterization */
    it('shows the hint of a break without tabs when it has neither code nor a plugin example', async () => {
        const [first, ...others] = STORED_REPORT.findings.filter(({ group }) => group === 'Break');
        const bare = {
            ...first,
            fix: 'keep the block.',
            code: undefined,
            detail: { ...first.detail, example: undefined, marker: undefined },
        };
        const page = open(`?pr=${PULL_REQUEST}`, {
            store: {
                [`pulls/${PULL_REQUEST}`]: pointer('ready'),
                [REPORT_PATH]: stored({ ...STORED_REPORT, findings: [bare, ...others] }),
            },
        });

        await page.finished();
        await page.wrapper.find('.tree__row.is--unit').trigger('click');
        await page.wrapper.find('.tree__entry[data-group="Break"]').trigger('click');

        expect(page.wrapper.find('.detail__tabs').exists()).toBe(false);
        expect(page.wrapper.find('.detail__section').text()).toBe('Hint: Keep the block.');
    });

    /** @characterization */
    it('says that a newer push has no report yet', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, {
            store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored(STORED_REPORT) },
            overrides: (url) =>
                url === `${API}/pulls/${PULL_REQUEST}`
                    ? respond({ head: { sha: OLDER_HEAD }, base: { ref: 'trunk' } })
                    : undefined,
        });

        await page.finished();

        expect(page.note()).toBe(`A newer push, ${OLDER_HEAD.slice(0, 12)}, has no report yet.`);
    });

    /** @characterization */
    it('shows the report a commit status links to, and links the latest one', async () => {
        const page = open(`?pr=${PULL_REQUEST}&base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, {
            store: { [`pulls/${PULL_REQUEST}`]: pointer('ready', OLDER_HEAD), [REPORT_PATH]: stored(STORED_REPORT) },
        });

        await page.finished();

        expect(page.hasReport()).toBe(true);
        expect(page.note()).toBe('This report is of an older push. Show the latest report');
        expect(page.wrapper.find('.page__note a').attributes('href')).toBe(`?pr=${PULL_REQUEST}`);
    });

    /** @characterization */
    it('links the run while the pipeline builds the report, and shows the report once it is done', async () => {
        const store = { [`pulls/${PULL_REQUEST}`]: pointer('building'), [REPORT_PATH]: stored(STORED_REPORT) };
        const page = open(`?pr=${PULL_REQUEST}`, { store });

        await page.finished();

        expect(page.notice()).toBe(`The pipeline is building the report of ${HEAD_COMMIT.slice(0, 12)}. Open the run`);
        expect(page.wrapper.find('.page__notice a').attributes('href')).toBe(RUN_URL);
        expect(page.scheduled.map(({ delay }) => delay)).toEqual([15_000]);

        store[`pulls/${PULL_REQUEST}`] = pointer('ready');
        page.scheduled[0].callback();
        await page.finished();

        expect(page.hasReport()).toBe(true);
        expect(page.raw()).toEqual([]);
    });

    /** @characterization */
    it('stops asking for a report that is building once another comparison started', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, { store: { [`pulls/${PULL_REQUEST}`]: pointer('building') } });

        await page.finished();
        await page.type(`${BASE_COMMIT}...${HEAD_COMMIT}`);
        await page.finished();
        const requests = page.requests.length;

        page.scheduled[0].callback();
        await page.finished();

        expect(page.requests).toHaveLength(requests);
    });

    /**
     * A run that stopped without marking its report as failed left it building, and the page asked again for 30 days
     * without offering to compare here.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('stops waiting for a report whose run stopped without marking it as failed', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, {
            store: { [`pulls/${PULL_REQUEST}`]: pointer('building') },
            now: minutesAfterStoring(60),
        });

        await page.finished();

        expect(page.notice()).toBe(
            `The pipeline did not finish the report of ${HEAD_COMMIT.slice(0, 12)}. Open the run Compare here`,
        );
        expect(page.wrapper.find('.page__notice a').attributes('href')).toBe(RUN_URL);
        expect(page.scheduled).toEqual([]);
    });

    /** @characterization */
    it('links the failed run and compares here on request', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, { store: { [`pulls/${PULL_REQUEST}`]: pointer('failed') } });

        await page.finished();

        expect(page.notice()).toBe(
            `The pipeline failed to build the report of ${HEAD_COMMIT.slice(0, 12)}. Open the run Compare here`,
        );

        await page.compareHere();
        await page.finished();

        expect(page.origin()).toMatch(/in this browser/);
    });

    /** @characterization */
    it.each([
        ['a pull request without a report', `?pr=${PULL_REQUEST}`, 'The pipeline has no report of pull request #7.'],
        [
            'an expired report',
            `?pr=${PULL_REQUEST}`,
            'The report of the pipeline expired after 30 days.',
            { [`pulls/${PULL_REQUEST}`]: pointer('ready') },
        ],
        [
            'commits without a report',
            `?pr=${PULL_REQUEST}&base=${BASE_COMMIT}&head=${HEAD_COMMIT}`,
            'The pipeline has no report of these commits.',
        ],
        [
            'a report of a format the page does not know',
            `?pr=${PULL_REQUEST}`,
            'The stored report has a format this page does not know.',
            { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [REPORT_PATH]: stored({ ...STORED_REPORT, version: 2 }) },
        ],
    ])('offers to compare here for %s', async (_case, search, message, store: Record<string, HttpResponse> = {}) => {
        const page = open(search, { store });

        await page.finished();

        expect(page.notice()).toContain(message);
        expect(page.hasCompareHere()).toBe(true);
        expect(page.raw()).toEqual([]);
    });

    /** @characterization */
    it('shows a stored report of two revisions', async () => {
        const page = open(`?base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, {
            store: { [REPORT_PATH]: stored(STORED_REPORT) },
        });

        await page.finished();

        expect(page.hasReport()).toBe(true);
        expect(page.raw()).toEqual([]);
    });

    /**
     * A report without findings said 'Nothing matches “”.' in the tree, like a search without a hit, and asked
     * to pick an entry from the empty tree.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('says that nothing changed when the report has no findings', async () => {
        const page = open(`?base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, {
            store: { [REPORT_PATH]: stored({ ...STORED_REPORT, findings: [] }) },
        });

        await page.finished();

        expect(page.wrapper.find('.split__empty').text()).toBe('Nothing in the public API changed.');
        expect(page.summary()).toBe('No breaks');
        expect(page.wrapper.find('.summary').text()).not.toContain('Pick an entry');
    });

    /**
     * A search numbered the entries of a rule again, so an entry found by a search opened another entry of its rule.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('opens the entry that a search found, also when its rule has another entry before it', async () => {
        const page = open(`?base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, {
            store: { [REPORT_PATH]: stored(STORED_REPORT) },
        });

        await page.finished();
        await page.wrapper.find('.split__search input').setValue('history_text');

        const entries = page.wrapper.findAll('.tree__entry');

        expect(entries).toHaveLength(1);
        await entries[0].trigger('click');

        expect(page.wrapper.find('.detail__title').text()).toContain('sw_example_state_card_state_history_text');
        expect(page.wrapper.find('.tree__entry').attributes('aria-current')).toBe('true');
    });

    /** @characterization */
    it('says that nothing matches a search without a hit', async () => {
        const page = open(`?base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, {
            store: { [REPORT_PATH]: stored(STORED_REPORT) },
        });

        await page.finished();
        await page.wrapper.find('.split__search input').setValue('no-such-unit');

        expect(page.wrapper.find('.split__empty').text()).toBe('Nothing matches “no-such-unit”.');
    });

    /** @characterization */
    it('links no run outside of GitHub and offers to compare here', async () => {
        const page = open(`?pr=${PULL_REQUEST}`, {
            store: {
                [`pulls/${PULL_REQUEST}`]: stored({
                    state: 'building',
                    base: BASE_COMMIT,
                    head: HEAD_COMMIT,
                    runUrl: 'javascript:alert(1)',
                    updatedAt: '2026-12-01T10:00:00Z',
                }),
            },
        });

        await page.finished();

        expect(page.wrapper.find('.page__notice a').exists()).toBe(false);
        expect(page.notice()).toBe('The stored pointer to the report is damaged. Compare here');
    });
});
