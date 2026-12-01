/**
 * @sw-package framework
 *
 * The Cloudflare Worker behind the compare page. Cloudflare serves the files of `dist/` itself and passes every
 * other request here. The Worker only reads the pointers and reports that `public-api-report.yml` stores in R2, so
 * it needs no secret.
 */
import { COMMIT_HASH_PATTERN } from '../../source/commit-hash';
import { pointerPath, reportPath } from '../stored-paths';

/** @private */
export interface StoredObject {
    body: ReadableStream | string;
}

/**
 * @private
 *
 * The part of the R2 binding that the Worker uses.
 */
export interface WorkerEnvironment {
    REPORTS: { get(key: string): Promise<StoredObject | null> };
}

/**
 * @private
 *
 * What the Worker answers, before it becomes a `Response`.
 */
export interface Answer {
    status: number;
    headers: Record<string, string>;
    body: StoredObject['body'];
}

const API = /^\/api\/(.+)$/;
const POINTER = new RegExp(`^${pointerPath('[1-9]\\d{0,6}')}$`);
const REPORT = new RegExp(`^${reportPath(COMMIT_HASH_PATTERN, COMMIT_HASH_PATTERN).replace('..', '\\.\\.')}$`);

/** A report of two commits never changes. A pointer changes with every push. */
const IMMUTABLE = 'public, max-age=31536000, immutable';
const NO_STORE = 'no-store';

function answer(body: StoredObject['body'], cacheControl: string, status = 200): Answer {
    return {
        status,
        headers: {
            'Content-Type': 'application/json; charset=utf-8',
            'Cache-Control': cacheControl,
            'X-Content-Type-Options': 'nosniff',
        },
        body,
    };
}

/** @private */
export async function answerRequest(
    { method, url }: Pick<Request, 'method' | 'url'>,
    environment: WorkerEnvironment,
): Promise<Answer> {
    if (method !== 'GET') {
        return answer('{"error":"Only GET."}', NO_STORE, 405);
    }

    const [, path = ''] = API.exec(new URL(url).pathname) ?? [];

    if (POINTER.test(path)) {
        const stored = await environment.REPORTS.get(`${path}.json`);

        return answer(stored?.body ?? '{"state":"none"}', NO_STORE);
    }

    if (REPORT.test(path)) {
        const stored = await environment.REPORTS.get(`${path}.json`);

        return stored === null ? answer('{"error":"There is no report."}', NO_STORE, 404) : answer(stored.body, IMMUTABLE);
    }

    return answer('{"error":"Not found."}', NO_STORE, 404);
}

/** @private */
export default {
    async fetch(request: Request, environment: WorkerEnvironment): Promise<Response> {
        const { body, status, headers } = await answerRequest(request, environment);

        return new Response(body, { status, headers });
    },
};
