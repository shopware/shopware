/**
 * @sw-package framework
 *
 * Keeps the reports of the comparisons in the browser in the Cache Storage, so the page shows them again on the
 * next visit instead of offering to compare once more.
 */
import { parseReport } from '../break-check/report';
import type { Report } from '../break-check/report';
import { cacheAddress, quietly } from './browser-caches';
import type { BrowserCaches } from './browser-caches';
import { textOf } from './http';
import type { ReportStore } from './report-store';

const CACHE_NAME = 'public-api-reports-v1';

/** @private */
export interface BrowserReportStore extends Pick<ReportStore, 'reportOf'> {
    keep(report: Report): Promise<void>;
}

const NOTHING_KEPT: BrowserReportStore = {
    reportOf: () => Promise.resolve(null),
    keep: () => Promise.resolve(),
};

/**
 * @private
 *
 * A report of another checker may differ, so the store only knows the reports of `checker`. Without `storage`, it
 * keeps nothing.
 */
export function browserReportStore(storage: BrowserCaches | undefined, checker: string): BrowserReportStore {
    if (storage === undefined) {
        return NOTHING_KEPT;
    }

    const opened = quietly(() => storage.open(CACHE_NAME));
    const keyOf = (base: string, head: string): string =>
        cacheAddress('public-api-reports', `${checker}/${base}..${head}`);

    return {
        async reportOf(base, head) {
            // A report that an older page kept in a format this page does not know is no report.
            const report = await quietly(async () => {
                const response = await (await opened)?.match(keyOf(base, head));

                return response === undefined ? undefined : parseReport(JSON.parse(await textOf(response)));
            });

            return report ?? null;
        },

        async keep(report) {
            await quietly(async () => {
                await (await opened)?.put(keyOf(report.base, report.head), new Response(JSON.stringify(report)));
            });
        },
    };
}
