/**
 * @sw-package framework
 * @jest-environment jsdom
 */
import fs from 'node:fs';
import path from 'node:path';
import type { Report } from '../break-check/report';
import type { HttpResponse } from './http';
import { startPage } from './page';
import {
    ADMINISTRATION,
    BASE_COMMIT,
    HEAD_COMMIT,
    PULL_REQUEST,
    REPOSITORY,
    fixtureCase,
    fixtureGitHub,
} from './testing/fixture-github';
import { respond } from './testing/http-response';

const MARKUP = fs.readFileSync(path.join(__dirname, 'index.html'), 'utf8');
const API = `https://api.github.com/repos/${REPOSITORY}`;
const RUN_URL = `https://github.com/${REPOSITORY}/actions/runs/123`;
const OLDER_HEAD = 'd'.repeat(40);
const CHECKER = 'c'.repeat(40);

const STORED_REPORT: Report = {
    version: 1,
    checker: CHECKER,
    base: BASE_COMMIT,
    head: HEAD_COMMIT,
    majorFlags: ['v6.8.0.0'],
    generatedAt: '2026-12-01T10:00:00.000Z',
    findings: [
        {
            group: 'Break',
            rule: 'block_missing',
            element: 'component:sw-card/block:sw_card_title',
            states: ['current'],
            explanation: 'The block <img src=x onerror=alert(1)> was removed.',
            at: 'src/app/sw-card.html.twig:3',
        },
    ],
};

function stored(body: unknown, status = 200): HttpResponse {
    return respond(body, status, { 'content-type': 'application/json; charset=utf-8' });
}

function pointer(state: 'building' | 'ready' | 'failed', head = HEAD_COMMIT): HttpResponse {
    return stored({ state, base: BASE_COMMIT, head, runUrl: RUN_URL, updatedAt: '2026-12-01T10:00:00Z' });
}

function one<Node extends HTMLElement = HTMLElement>(selector: string): Node {
    const node = document.querySelector<Node>(selector);

    if (node === null) {
        throw new Error(`The page has no ${selector}.`);
    }

    return node;
}

describe('the compare page', () => {
    const blockMoved = fixtureCase('block-moved');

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
        const scheduled: Array<{ callback: () => void; delay: number }> = [];
        const addresses: string[] = [];
        const authorizations: Array<string | undefined> = [];
        let releaseHeldBack = (): void => {};
        const heldBack = new Promise<void>((resolve) => {
            releaseHeldBack = resolve;
        });

        document.documentElement.innerHTML = MARKUP;
        startPage({
            document,
            location: { search },
            history: { replaceState: (_state, _unused, url) => addresses.push(String(url)) },
            later: (callback, delay) => scheduled.push({ callback, delay }),
            fetch: async (url, init) => {
                authorizations.push(init?.headers.Authorization);

                if (holdBack(url)) {
                    await heldBack;
                }

                return github.fetch(url, init);
            },
            repository: REPOSITORY,
            administration: ADMINISTRATION,
        });

        return {
            requests: github.requests,
            scheduled,
            store,
            addresses,
            authorizations,
            releaseHeldBack,
            field: (name: string) => one<HTMLInputElement>(`[name="${name}"]`),
            status: () => one('#compare-status'),
            report: () => one('#compare-report'),
            compare: () => one('#compare-submit').click(),
            compareHere: () => one<HTMLButtonElement>('#compare-here'),
            async finished() {
                for (let turn = 0; turn < 500 && one<HTMLButtonElement>('#compare-submit').disabled; turn += 1) {
                    await new Promise((resolve) => {
                        setTimeout(resolve, 1);
                    });
                }
            },
        };
    }

    it('compares the pull request that the address names', async () => {
        const page = open(`?pr=${PULL_REQUEST}`);

        await page.finished();

        expect(page.field('pr').value).toBe(String(PULL_REQUEST));
        expect(page.report().querySelector('pre')?.textContent).toBe(blockMoved.expectedSummary);
        expect(page.status().textContent).toBe(
            `Compared ${BASE_COMMIT.slice(0, 12)} with ${HEAD_COMMIT.slice(0, 12)} in this browser.`,
        );
        expect(page.report().querySelector('a')?.getAttribute('href')).toBe(
            `https://github.com/${REPOSITORY}/blob/${HEAD_COMMIT}/${ADMINISTRATION}/src/app/component/base/sw-example-state-card/sw-example-state-card.html.twig#L59`,
        );
    });

    it('compares the two revisions of the form and puts them into the address', async () => {
        const page = open('', {
            overrides: (url) => {
                if (url === `${API}/commits/v6.7.0.0`) {
                    return respond(BASE_COMMIT);
                }

                return url === `${API}/commits/trunk` ? respond(HEAD_COMMIT) : undefined;
            },
        });

        page.field('base').value = 'v6.7.0.0';
        page.field('head').value = 'trunk';
        page.compare();
        await page.finished();

        expect(page.addresses).toEqual(['?base=v6.7.0.0&head=trunk']);
        expect(page.report().querySelector('h2')?.textContent).toBe('Public API check failed: 2 unannounced breaks.');
    });

    it('waits for input when the address names nothing', () => {
        const page = open('');

        expect(page.requests).toEqual([]);
        expect(page.status().textContent).toBe('');
    });

    it('asks for a pull request or two revisions when the form holds neither', () => {
        const page = open('');

        page.field('base').value = 'trunk';
        page.compare();

        expect(page.status().textContent).toBe('Enter a pull request, or a base and a head.');
        expect(page.requests).toEqual([]);
    });

    it('shows what GitHub answered instead of a report when the comparison fails', async () => {
        const page = open('?pr=404');

        await page.finished();

        expect(page.status().textContent).toBe('GitHub does not know pull request #404.');
        expect(page.status().classList.contains('is-error')).toBe(true);
        expect(page.report().childElementCount).toBe(0);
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
            holdBack: (url) => url.startsWith('https://raw.githubusercontent.com/') && !url.endsWith(template),
        });

        await page.finished();
        page.releaseHeldBack();
        await new Promise((resolve) => {
            setTimeout(resolve);
        });

        expect(page.status().textContent).toMatch(/^GitHub did not deliver .*sw-example-state-card\.html\.twig/);
        expect(page.status().classList.contains('is-error')).toBe(true);
        expect(one<HTMLProgressElement>('#compare-progress').hidden).toBe(true);
    });

    it('sends the token of the form to GitHub', async () => {
        const page = open('');

        page.field('pr').value = String(PULL_REQUEST);
        page.field('token').value = 'secret';
        page.compare();
        await page.finished();

        expect(page.authorizations).toContain('Bearer secret');
    });

    /**
     * The pipeline stores a report for every push of a pull request, and the page shows it instead of loading
     * thousands of files.
     */
    describe('with the reports of the pipeline', () => {
        const reportPath = `reports/${BASE_COMMIT}..${HEAD_COMMIT}`;
        const raw = (requests: string[]) => requests.filter((url) => url.startsWith('https://raw.githubusercontent.com/'));

        /** @characterization */
        it('shows the stored report of a pull request without loading its files', async () => {
            const page = open(`?pr=${PULL_REQUEST}`, {
                store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [reportPath]: stored(STORED_REPORT) },
            });

            await page.finished();

            expect(page.status().textContent).toBe(
                `Report of the pipeline from Tue, 01 Dec 2026 10:00:00 GMT: compared ${BASE_COMMIT.slice(0, 12)} with ${HEAD_COMMIT.slice(0, 12)}, checked with ${CHECKER.slice(0, 12)}.`,
            );
            expect(page.report().querySelector('h2')?.textContent).toBe('Public API check failed: 1 unannounced break.');
            expect(page.report().querySelector('.finding-source')?.getAttribute('href')).toBe(
                `https://github.com/${REPOSITORY}/blob/${HEAD_COMMIT}/${ADMINISTRATION}/src/app/sw-card.html.twig#L3`,
            );
            expect(page.report().querySelector('img')).toBeNull();
            expect(raw(page.requests)).toEqual([]);
            expect(page.requests.filter((url) => url.startsWith(API))).toEqual([`${API}/pulls/${PULL_REQUEST}`]);
        });

        /** @characterization */
        it('says that a newer push has no report yet', async () => {
            const page = open(`?pr=${PULL_REQUEST}`, {
                store: { [`pulls/${PULL_REQUEST}`]: pointer('ready'), [reportPath]: stored(STORED_REPORT) },
                overrides: (url) =>
                    url === `${API}/pulls/${PULL_REQUEST}`
                        ? respond({ head: { sha: OLDER_HEAD }, base: { ref: 'trunk' } })
                        : undefined,
            });

            await page.finished();

            expect(page.report().querySelector('.compare-note')?.textContent).toBe(
                `A newer push, ${OLDER_HEAD.slice(0, 12)}, has no report yet.`,
            );
        });

        /** @characterization */
        it('shows the report a commit status links to, and links the latest one', async () => {
            const page = open(`?pr=${PULL_REQUEST}&base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, {
                store: { [`pulls/${PULL_REQUEST}`]: pointer('ready', OLDER_HEAD), [reportPath]: stored(STORED_REPORT) },
            });

            await page.finished();

            expect(page.report().querySelector('.finding')).not.toBeNull();
            expect(page.report().querySelector('.compare-note')?.textContent).toBe(
                'This report is of an older push. Show the latest report',
            );
            expect(page.report().querySelector('.compare-note a')?.getAttribute('href')).toBe(`?pr=${PULL_REQUEST}`);
        });

        /** @characterization */
        it('links the run while the pipeline builds the report, and shows the report once it is done', async () => {
            const store = { [`pulls/${PULL_REQUEST}`]: pointer('building'), [reportPath]: stored(STORED_REPORT) };
            const page = open(`?pr=${PULL_REQUEST}`, { store });

            await page.finished();

            expect(page.status().textContent).toBe(
                `The pipeline is building the report of ${HEAD_COMMIT.slice(0, 12)}. Open the run`,
            );
            expect(page.status().querySelector('a')?.getAttribute('href')).toBe(RUN_URL);
            expect(page.scheduled.map(({ delay }) => delay)).toEqual([15_000]);

            store[`pulls/${PULL_REQUEST}`] = pointer('ready');
            page.scheduled[0].callback();
            await page.finished();

            expect(page.report().querySelector('.finding')).not.toBeNull();
            expect(raw(page.requests)).toEqual([]);
        });

        /** @characterization */
        it('stops asking for a report that is building once another comparison started', async () => {
            const page = open(`?pr=${PULL_REQUEST}`, { store: { [`pulls/${PULL_REQUEST}`]: pointer('building') } });

            await page.finished();
            page.field('pr').value = '';
            page.field('base').value = BASE_COMMIT;
            page.field('head').value = HEAD_COMMIT;
            page.compare();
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

            expect(page.status().textContent).toBe(
                `The pipeline failed to build the report of ${HEAD_COMMIT.slice(0, 12)}. Open the run`,
            );
            expect(page.status().classList.contains('is-error')).toBe(true);

            page.compareHere().click();
            await page.finished();

            expect(page.report().querySelector('pre')?.textContent).toBe(blockMoved.expectedSummary);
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
        ])('offers to compare here for %s', async (_case, search, message, store: Record<string, HttpResponse> = {}) => {
            const page = open(search, { store });

            await page.finished();

            expect(page.status().textContent).toContain(message);
            expect(page.compareHere().hidden).toBe(false);
            expect(raw(page.requests)).toEqual([]);
        });

        /** @characterization */
        it('offers to compare here when the stored report has a format the page does not know', async () => {
            const page = open(`?pr=${PULL_REQUEST}`, {
                store: {
                    [`pulls/${PULL_REQUEST}`]: pointer('ready'),
                    [reportPath]: stored({ ...STORED_REPORT, version: 2 }),
                },
            });

            await page.finished();

            expect(page.status().textContent).toBe('The stored report has a format this page does not know.');
        });

        /** @characterization */
        it('shows a stored report of two revisions', async () => {
            const page = open(`?base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, {
                store: { [reportPath]: stored(STORED_REPORT) },
            });

            await page.finished();

            expect(page.report().querySelector('.finding')).not.toBeNull();
            expect(raw(page.requests)).toEqual([]);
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

            expect(page.status().querySelector('a')).toBeNull();
            expect(page.status().textContent).toBe('The stored pointer to the report is damaged.');
            expect(page.compareHere().hidden).toBe(false);
        });

        /** @characterization */
        it('judges a comparison in the browser by the major flags of the head', async () => {
            const page = open(`?pr=${PULL_REQUEST}`);

            await page.finished();

            expect(page.requests).toContain(
                `https://raw.githubusercontent.com/${REPOSITORY}/${HEAD_COMMIT}/src/Core/Framework/Resources/config/packages/feature.yaml`,
            );
        });
    });
});
