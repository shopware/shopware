/**
 * @sw-package framework
 *
 * The page from the address or the field to a comparison in the browser, and what it says when one fails.
 */
import { flushPromises } from '@vue/test-utils';
import { BASE_COMMIT, HEAD_COMMIT, PULL_REQUEST, REPOSITORY } from '../../testing/fixture-github';
import { respond } from '../../testing/http-response';
import { API, RAW, CHECKER, open } from './page';

describe('scripts/generate-public-api/compare-page/view/compare-page in the browser', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    /** @characterization */
    it('compares the pull request that the address names in the browser when there is no Worker', async () => {
        const page = open(`?pr=${PULL_REQUEST}`);

        await page.finished();

        expect(page.summary()).toMatch(/^2 breaks in \d+ units?$/);
        expect(page.origin()).toMatch(
            new RegExp(
                `^Compared ${BASE_COMMIT.slice(0, 12)} with ${HEAD_COMMIT.slice(0, 12)} in this browser on .+ GMT, with the checker of ${CHECKER.slice(0, 12)}\\.$`,
            ),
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
});
