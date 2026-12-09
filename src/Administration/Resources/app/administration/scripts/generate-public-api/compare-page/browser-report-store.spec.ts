/**
 * @sw-package framework
 */
import { browserReportStore } from './browser-report-store';
import { STORED_REPORT } from './view/compare-page.spec/page';
import { memoryCacheStorage, storageWith } from './testing/memory-cache-storage';

describe('browserReportStore', () => {
    /** @characterization */
    it('gives back a report it kept', async () => {
        const store = browserReportStore(memoryCacheStorage(), STORED_REPORT.checker);

        await store.keep(STORED_REPORT);

        await expect(store.reportOf(STORED_REPORT.base, STORED_REPORT.head)).resolves.toEqual(STORED_REPORT);
    });

    /** @characterization */
    it('knows no report of another checker', async () => {
        const storage = memoryCacheStorage();

        await browserReportStore(storage, STORED_REPORT.checker).keep(STORED_REPORT);

        await expect(
            browserReportStore(storage, 'e'.repeat(40)).reportOf(STORED_REPORT.base, STORED_REPORT.head),
        ).resolves.toBeNull();
    });

    /** @characterization */
    it('knows no report that an older page kept in another format', async () => {
        const store = browserReportStore(memoryCacheStorage(), STORED_REPORT.checker);

        await store.keep({ ...STORED_REPORT, version: 2 } as unknown as typeof STORED_REPORT);

        await expect(store.reportOf(STORED_REPORT.base, STORED_REPORT.head)).resolves.toBeNull();
    });

    /** @characterization */
    it.each([
        ['has no Cache Storage', undefined],
        ['refuses to open the cache', storageWith(() => Promise.reject(new Error('The operation is insecure.')))],
    ])('keeps nothing where the browser %s', async (_case, storage) => {
        const store = browserReportStore(storage, STORED_REPORT.checker);

        await store.keep(STORED_REPORT);

        await expect(store.reportOf(STORED_REPORT.base, STORED_REPORT.head)).resolves.toBeNull();
    });
});
