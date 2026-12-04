/**
 * @sw-package framework
 *
 * The page on a second visit to a comparison that this browser already ran.
 */
import { BASE_COMMIT, HEAD_COMMIT, PULL_REQUEST } from '../../testing/fixture-github';
import { respond } from '../../testing/http-response';
import { memoryCacheStorage } from '../../testing/memory-cache-storage';
import { API, CHECKER, OLDER_HEAD, open } from './page';

const COMPARED_HERE = new RegExp(
    `^Compared ${BASE_COMMIT.slice(0, 12)} with ${HEAD_COMMIT.slice(0, 12)} in this browser on .+ GMT, with the checker of ${CHECKER.slice(0, 12)}\\.$`,
);

describe('scripts/generate-public-api/compare-page/view/compare-page with the reports of this browser', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    /** @characterization */
    it('shows the report of an earlier comparison here without offering to compare again', async () => {
        const caches = memoryCacheStorage();
        const first = open(`?pr=${PULL_REQUEST}`, { store: {}, caches });

        await first.finished();
        await first.compareHere();
        await first.finished();

        const again = open(`?pr=${PULL_REQUEST}`, { store: {}, caches });

        await again.finished();

        expect(again.hasCompareHere()).toBe(false);
        expect(again.summary()).toBe(first.summary());
        expect(again.origin()).toMatch(COMPARED_HERE);
        expect(again.raw()).toEqual([]);
    });

    /** @characterization */
    it('offers to compare again after a newer push to the pull request', async () => {
        const caches = memoryCacheStorage();
        const first = open(`?pr=${PULL_REQUEST}`, { store: {}, caches });

        await first.finished();
        await first.compareHere();
        await first.finished();

        const again = open(`?pr=${PULL_REQUEST}`, {
            store: {},
            caches,
            overrides: (url) => {
                if (url === `${API}/pulls/${PULL_REQUEST}`) {
                    return respond({ head: { sha: OLDER_HEAD }, base: { ref: 'trunk' } });
                }

                return url.startsWith(`${API}/compare/trunk...${OLDER_HEAD}`)
                    ? respond({ merge_base_commit: { sha: BASE_COMMIT } })
                    : undefined;
            },
        });

        await again.finished();

        expect(again.hasCompareHere()).toBe(true);
    });

    /** @characterization */
    it('offers to compare here when GitHub does not name the commits of the pull request', async () => {
        const caches = memoryCacheStorage();
        const first = open(`?pr=${PULL_REQUEST}`, { store: {}, caches });

        await first.finished();
        await first.compareHere();
        await first.finished();

        const again = open(`?pr=${PULL_REQUEST}`, {
            store: {},
            caches,
            overrides: (url) => (url.startsWith(API) ? respond({}, 403, { 'x-ratelimit-remaining': '0' }) : undefined),
        });

        await again.finished();

        expect(again.notice()).toBe(
            `The pipeline has no report of pull request #${PULL_REQUEST}. It reports on pull requests into trunk that change the Administration, and keeps a report for 30 days. Compare here`,
        );
    });

    /** @characterization */
    it('shows the report of two revisions it compared before without loading their files', async () => {
        const caches = memoryCacheStorage();
        const first = open(`?base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, { caches });

        await first.finished();

        const again = open(`?base=${BASE_COMMIT}&head=${HEAD_COMMIT}`, { caches });

        await again.finished();

        expect(again.summary()).toBe(first.summary());
        expect(again.origin()).toMatch(COMPARED_HERE);
        expect(again.raw()).toEqual([]);
    });
});
