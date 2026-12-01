/**
 * @sw-package framework
 */
import { DeviceHelperPlugin } from '@shopware-ag/meteor-component-library';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { compareCommitTrees } from '../../break-check/comparison';
import { reportOf } from '../../break-check/report';
import type { Report } from '../../break-check/report';
import { readSourceTree } from '../../source/source-tree';
import type { HttpResponse } from '../http';
import {
    BASE_COMMIT,
    HEAD_COMMIT,
    PULL_REQUEST,
    REPOSITORY,
    featureRegistryOf,
    fixtureCase,
    fixtureGitHub,
} from '../testing/fixture-github';
import { respond } from '../testing/http-response';
import ComparePage from './compare-page.vue';

const API = `https://api.github.com/repos/${REPOSITORY}`;
const RAW = 'https://raw.githubusercontent.com/';
const RUN_URL = `https://github.com/${REPOSITORY}/actions/runs/123`;
const OLDER_HEAD = 'd'.repeat(40);
const CHECKER = 'c'.repeat(40);
const REPORT_PATH = `reports/${BASE_COMMIT}..${HEAD_COMMIT}`;

const blockMoved = fixtureCase('block-moved');

/** The report the pipeline writes for the fixture, with a finding whose text holds markup. */
const STORED_REPORT: Report = (() => {
    const report = reportOf(
        compareCommitTrees(
            { base: BASE_COMMIT, head: HEAD_COMMIT },
            { baseTree: readSourceTree(blockMoved.beforeRoot), headTree: readSourceTree(blockMoved.afterRoot) },
            featureRegistryOf(blockMoved.majorFlags),
        ),
        CHECKER,
        new Date('2026-12-01T10:00:00Z'),
    );
    const [first, ...others] = report.findings;

    return {
        ...report,
        findings: [{ ...first, explanation: `<img src=x onerror=alert(1)> ${first.explanation}` }, ...others],
    };
})();

function stored(body: unknown, status = 200): HttpResponse {
    return respond(body, status, { 'content-type': 'application/json; charset=utf-8' });
}

function pointer(state: 'building' | 'ready' | 'failed', head = HEAD_COMMIT): HttpResponse {
    return stored({ state, base: BASE_COMMIT, head, runUrl: RUN_URL, updatedAt: '2026-12-01T10:00:00Z' });
}

interface OpenOptions {
    /** Answers an address before the fixture does. */
    overrides?: (url: string) => HttpResponse | undefined;
    /** These addresses get their answer only once the test calls `releaseHeldBack`. */
    holdBack?: (url: string) => boolean;
    /** What the Worker answers, by the address below `api/`. Without it, the page has no Worker. */
    store?: Record<string, HttpResponse>;
}

function open(search: string, { overrides, holdBack = () => false, store }: OpenOptions = {}) {
    // Like the Worker: a pull request without a pointer has none, and a missing report is a 404.
    const fromStore = (address: string): HttpResponse =>
        store?.[address] ?? (address.startsWith('pulls/') ? stored({ state: 'none' }) : stored({}, 404));
    const github = fixtureGitHub(
        blockMoved,
        (url) => overrides?.(url) ?? (store && url.startsWith('api/') ? fromStore(url.slice(4)) : undefined),
    );
    const addresses: string[] = [];
    const authorizations: Array<string | undefined> = [];
    const scheduled: Array<{ callback: () => void; delay: number }> = [];
    let releaseHeldBack = (): void => {};
    const heldBack = new Promise<void>((resolve) => {
        releaseHeldBack = resolve;
    });

    const wrapper: VueWrapper = mount(ComparePage, {
        attachTo: document.body,
        props: {
            environment: {
                location: { search },
                history: { replaceState: (_state: unknown, _unused: string, url: string) => addresses.push(url) },
                later: (callback: () => void, delay: number) => scheduled.push({ callback, delay }),
                checker: CHECKER,
                fetch: async (url: string, init?: { headers: Record<string, string> }) => {
                    authorizations.push(init?.headers.Authorization);

                    if (holdBack(url)) {
                        await heldBack;
                    }

                    return github.fetch(url, init);
                },
            },
        },
        global: {
            plugins: [
                createI18n({ legacy: false, locale: 'en', fallbackLocale: 'en' }),
                DeviceHelperPlugin,
            ],
        },
    });

    const text = (selector: string): string => wrapper.find(selector).text().replace(/\s+/g, ' ').trim();

    return {
        wrapper,
        requests: github.requests,
        raw: () => github.requests.filter((url) => url.startsWith(RAW)),
        addresses,
        authorizations,
        scheduled,
        releaseHeldBack,
        notice: () => (wrapper.find('.page__notice').exists() ? text('.page__notice') : ''),
        summary: () => text('.summary__title'),
        origin: () => text('.summary__small'),
        note: () => text('.page__note'),
        hasReport: () => wrapper.find('.split').exists(),
        hasCompareHere: () => wrapper.findAll('button').some((button) => button.text() === 'Compare here'),
        async compareHere() {
            const button = wrapper.findAll('button').find((one) => one.text() === 'Compare here');

            if (button === undefined) {
                throw new Error('The page offers no Compare here.');
            }

            await button.trigger('click');
        },
        async type(value: string) {
            await wrapper.find('.page__compare input[type="text"]').setValue(value);
            await wrapper.find('form').trigger('submit');
        },
        async finished() {
            await flushPromises();

            for (let turn = 0; turn < 500 && wrapper.find('.mt-progress-bar').exists(); turn += 1) {
                await new Promise((resolve) => {
                    setTimeout(resolve, 1);
                });
            }

            await flushPromises();
        },
    };
}

describe('scripts/generate-public-api/compare-page/view/compare-page', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    /** @characterization */
    it('compares the pull request that the address names in the browser when there is no Worker', async () => {
        const page = open(`?pr=${PULL_REQUEST}`);

        await page.finished();

        expect(page.summary()).toMatch(/^2 breaks in \d+ units?$/);
        expect(page.origin()).toBe(
            `Compared ${BASE_COMMIT.slice(0, 12)} with ${HEAD_COMMIT.slice(0, 12)} in this browser, with the checker of ${CHECKER.slice(0, 12)}.`,
        );
        expect(page.wrapper.find<HTMLInputElement>('.page__compare input[type="text"]').element.value).toBe(
            `#${PULL_REQUEST}`,
        );
    });

    /** @characterization */
    it('compares the two revisions typed into the field and puts them into the address', async () => {
        const page = open('', {
            overrides: (url) => {
                if (url === `${API}/commits/v6.7.0.0`) {
                    return respond(BASE_COMMIT);
                }

                return url === `${API}/commits/trunk` ? respond(HEAD_COMMIT) : undefined;
            },
        });

        await page.type('v6.7.0.0...trunk');
        await page.finished();

        expect(page.addresses).toEqual(['?base=v6.7.0.0&head=trunk']);
        expect(page.summary()).toMatch(/^2 breaks in/);
    });

    /** @characterization */
    it('waits for input when the address names nothing', async () => {
        const page = open('');

        await flushPromises();

        expect(page.requests).toEqual([]);
        expect(page.wrapper.text()).toContain('Lists what changes for plugins between two states of the Administration.');
    });

    /** @characterization */
    it('asks for a pull request or two revisions when the field holds neither', async () => {
        const page = open('');

        await page.type('trunk');

        expect(page.wrapper.text()).toContain('Enter a pull request number or link, or two revisions as base...head.');
        expect(page.requests).toEqual([]);
    });

    /** @characterization */
    it('shows what GitHub answered instead of a report when the comparison fails', async () => {
        const page = open('?pr=404');

        await page.finished();

        expect(page.notice()).toBe('GitHub does not know pull request #404.');
        expect(page.wrapper.find('.page__notice.is--failed').exists()).toBe(true);
        expect(page.hasReport()).toBe(false);
    });

    /**
     * The downloads that were still running after a file failed reported their progress over the error.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('keeps the error of a file that does not arrive while other files still load', async () => {
        const template = 'sw-example-state-card.html.twig';
        const page = open(`?pr=${PULL_REQUEST}`, {
            overrides: (url) => (url.endsWith(template) ? respond('', 502) : undefined),
            holdBack: (url) => url.startsWith(RAW) && !url.endsWith(template),
        });

        await page.finished();
        page.releaseHeldBack();
        await flushPromises();

        expect(page.notice()).toMatch(/^GitHub did not deliver .*sw-example-state-card\.html\.twig/);
        expect(page.wrapper.find('.mt-progress-bar').exists()).toBe(false);
    });

    /** @characterization */
    it('asks for a token when GitHub refuses more requests, and sends it to the API', async () => {
        let refused = true;
        const page = open(`?pr=${PULL_REQUEST}`, {
            overrides: (url) =>
                refused && url.startsWith(API) ? respond({}, 403, { 'x-ratelimit-remaining': '0' }) : undefined,
        });

        await page.finished();

        expect(page.notice()).toMatch(/^GitHub allows 60 requests per hour without a login/);

        refused = false;
        await page.wrapper.find('.page__token input').setValue('secret');
        await page.type(`#${PULL_REQUEST}`);
        await page.finished();

        expect(page.authorizations).toContain('Bearer secret');
        expect(page.hasReport()).toBe(true);
    });

    /** @characterization */
    it('judges a comparison in the browser by the major flags of the head', async () => {
        const page = open(`?pr=${PULL_REQUEST}`);

        await page.finished();

        expect(page.requests).toContain(
            `${RAW}${REPOSITORY}/${HEAD_COMMIT}/src/Core/Framework/Resources/config/packages/feature.yaml`,
        );
    });

    describe('with the reports of the pipeline', () => {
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
        it('shows the fix of a break without tabs when it has neither code nor a plugin example', async () => {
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
            expect(page.wrapper.find('.detail__section').text()).toBe('Fix: Keep the block.');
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
});
