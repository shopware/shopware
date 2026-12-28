/**
 * @sw-package discovery
 */
import { notifications, openLayoutEditor } from './fixtures';

describe('module/sw-cms/page/sw-cms-detail/load-page', () => {
    /**
     * Opening a deleted layout threw a second error inside the load error handling,
     * because it read `statusText` from an error without a response.
     */
    describe('a layout that cannot be loaded', () => {
        /** @characterization */
        it('returns to the layout listing with a notification when the layout does not exist', async () => {
            const router = await openLayoutEditor(() => Promise.resolve(null));

            expect(notifications()).toEqual([
                expect.objectContaining({
                    variant: 'error',
                    message: 'sw-cms.detail.notification.messageLayoutNotFound',
                }),
            ]);
            expect(router.currentRoute.value.name).toBe('sw.cms.index');
        });

        /** @characterization */
        it.each([
            ['without a response', {}],
            ['with an empty status text, as over HTTP/2', { response: { statusText: '' } }],
        ])('says that the layout could not be loaded when the request fails %s', async (_, failure) => {
            // The editor logs every load error as a warning.
            jest.spyOn(console, 'warn').mockImplementation(() => {});
            await openLayoutEditor(() => Promise.reject(Object.assign(new Error('Network Error'), failure)));

            expect(notifications()).toEqual([
                expect.objectContaining({
                    variant: 'error',
                    title: 'Network Error',
                    message: 'sw-cms.detail.notification.messageLayoutNotLoaded',
                }),
            ]);
        });

        /** @characterization */
        it('shows the status text of a failed request', async () => {
            jest.spyOn(console, 'warn').mockImplementation(() => {});
            await openLayoutEditor(() =>
                Promise.reject(Object.assign(new Error('Request failed'), { response: { statusText: 'Forbidden' } })),
            );

            expect(notifications()).toEqual([
                expect.objectContaining({
                    variant: 'error',
                    title: 'Request failed',
                    message: 'Forbidden',
                }),
            ]);
        });
    });
});
