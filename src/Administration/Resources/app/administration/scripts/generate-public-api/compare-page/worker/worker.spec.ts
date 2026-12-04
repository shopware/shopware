/**
 * @sw-package framework
 */
import { answerRequest } from './worker';
import type { WorkerEnvironment } from './worker';

const BASE = 'b'.repeat(40);
const HEAD = 'a'.repeat(40);
const POINTER = JSON.stringify({ state: 'ready', base: BASE, head: HEAD });
const REPORT = JSON.stringify({ version: 1, findings: [] });

/**
 * The Worker serves what the pipeline stored, and nothing else of the bucket.
 */
describe('scripts/generate-public-api/compare-page/worker', () => {
    const keys: string[] = [];
    const environment: WorkerEnvironment = {
        REPORTS: {
            get: (key) => {
                keys.push(key);
                const stored: Record<string, string> = {
                    'pulls/7.json': POINTER,
                    [`reports/${BASE}..${HEAD}.json`]: REPORT,
                };

                return Promise.resolve(key in stored ? { body: stored[key] } : null);
            },
        },
    };

    const get = (path: string, method = 'GET') =>
        answerRequest({ method, url: `https://compare.example${path}` }, environment);

    beforeEach(() => {
        keys.length = 0;
    });

    /** @characterization */
    it('answers with the pointer of a pull request, never from a cache', async () => {
        const response = await get('/api/pulls/7');

        expect(response.status).toBe(200);
        expect(response.body).toBe(POINTER);
        expect(response.headers['Cache-Control']).toBe('no-store');
        expect(response.headers['Content-Type']).toBe('application/json; charset=utf-8');
    });

    /** @characterization */
    it('says that a pull request has no report', async () => {
        const response = await get('/api/pulls/8');

        expect(response.status).toBe(200);
        expect(response.body).toBe('{"state":"none"}');
    });

    /** @characterization */
    it('answers with a report that browsers may keep, because it never changes', async () => {
        const response = await get(`/api/reports/${BASE}..${HEAD}`);

        expect(response.body).toBe(REPORT);
        expect(response.headers['Cache-Control']).toBe('public, max-age=31536000, immutable');
        expect(response.headers['X-Content-Type-Options']).toBe('nosniff');
    });

    /** @characterization */
    it('answers 404 for a report that is not stored', async () => {
        const response = await get(`/api/reports/${HEAD}..${BASE}`);

        expect(response.status).toBe(404);
        expect(response.headers['Cache-Control']).toBe('no-store');
    });

    /** @characterization */
    it.each([
        '/api/pulls/0',
        '/api/pulls/7.json',
        '/api/pulls/..%2Freports',
        '/api/reports/trunk..main',
        `/api/reports/${BASE}..${HEAD}/../../secret`,
        '/api/other',
        '/secret.json',
    ])('reads nothing from the bucket for %s', async (path) => {
        const response = await get(path);

        expect(response.status).toBe(404);
        expect(keys).toEqual([]);
    });

    /** @characterization */
    it('only answers GET', async () => {
        const response = await get('/api/pulls/7', 'POST');

        expect(response.status).toBe(405);
        expect(keys).toEqual([]);
    });
});
