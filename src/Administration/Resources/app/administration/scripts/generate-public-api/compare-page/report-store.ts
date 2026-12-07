/**
 * @sw-package framework
 *
 * Reads the pointers and reports that the pipeline stored, through the Worker that serves the page.
 */
import { parsePointer, parseReport } from '../break-check/report';
import type { PullRequestPointer, Report } from '../break-check/report';
import { isCommitHash } from '../source/commit-hash';
import type { HttpFetch, HttpResponse } from './http';
import { pointerPath, reportPath } from './stored-paths';

/**
 * @private
 *
 * `null` means that the store can't answer, for example because the page is opened as a file. The page then
 * compares in the browser right away.
 */
export interface ReportStore {
    pointerOf(pullRequest: number): Promise<PullRequestPointer | null>;
    /** `null` also when the store has no report for the two commits. */
    reportOf(base: string, head: string): Promise<Report | null>;
}

/** @private */
export function createReportStore(fetch: HttpFetch, root = 'api'): ReportStore {
    /** Only an answer of the Worker counts. A static host answers its own 404 page. */
    const read = async (path: string): Promise<HttpResponse | null> => {
        const response = await fetch(`${root}/${path}`).catch(
            () => /* Without a Worker, the page compares in the browser. */ null,
        );

        return response?.ok && response.headers.get('content-type')?.startsWith('application/json') ? response : null;
    };

    return {
        async pointerOf(pullRequest) {
            const response = await read(pointerPath(pullRequest));

            return response === null ? null : parsePointer(await response.json());
        },

        async reportOf(base, head) {
            if (!isCommitHash(base) || !isCommitHash(head)) {
                return null;
            }

            const response = await read(reportPath(base, head));

            return response === null ? null : parseReport(await response.json());
        },
    };
}
