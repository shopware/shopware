/**
 * @sw-package discovery
 */
import { shallowMount } from '@vue/test-utils';
import 'src/module/sw-cms/mixin/sw-cms-state.mixin';

const routerPush = jest.fn(() => Promise.resolve());

async function createWrapper(loadPage: () => Promise<unknown>) {
    return shallowMount(await wrapTestComponent('sw-cms-detail', { sync: true }), {
        global: {
            mocks: {
                $route: { params: { id: 'layout-id' } },
                $router: { push: routerPush },
            },
            provide: {
                repositoryFactory: {
                    create: () => ({ get: loadPage }),
                },
                mediaDefaultFolderService: {
                    getDefaultFolderId: () => Promise.resolve('folder-id'),
                },
                cmsDataResolverService: {
                    resolve: () => Promise.resolve(),
                },
                cmsService: {
                    getCmsBlockRegistry: () => ({}),
                },
                cmsPageTypeService: {
                    getType: () => ({}),
                },
                systemConfigApiService: {},
                entityFactory: {},
                entityHydrator: {},
                loginService: {},
                appCmsService: {},
            },
        },
    });
}

describe('module/sw-cms/page/sw-cms-detail/load-page', () => {
    let createNotification: jest.SpyInstance;

    beforeEach(() => {
        Shopware.Store.get('cmsPage').$reset();
        createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
    });

    afterEach(() => {
        jest.restoreAllMocks();
        routerPush.mockClear();
    });

    /**
     * Opening a deleted layout threw a second error inside the load error handling,
     * because it read `statusText` from an error without a response.
     * @regression
     * @see https://github.com/shopware/merchant-assistant-service/issues/2286
     */
    describe('a layout that cannot be loaded', () => {
        /** @regression */
        it('returns to the layout listing with a notification when the layout does not exist', async () => {
            await createWrapper(() => Promise.resolve(null));
            await flushPromises();

            expect(createNotification).toHaveBeenCalledWith(
                expect.objectContaining({
                    variant: 'error',
                    message: 'sw-cms.detail.notification.messageLayoutNotFound',
                }),
            );
            expect(routerPush).toHaveBeenCalledWith({ name: 'sw.cms.index' });
        });

        /** @regression */
        it('shows the error when the request fails without a response', async () => {
            // The editor logs every load error as a warning.
            jest.spyOn(console, 'warn').mockImplementation(() => {});
            await createWrapper(() => Promise.reject(new Error('Network Error')));
            await flushPromises();

            expect(createNotification).toHaveBeenCalledWith(
                expect.objectContaining({
                    variant: 'error',
                    title: 'Network Error',
                }),
            );
        });

        /** @characterization */
        it('shows the status text of a failed request', async () => {
            jest.spyOn(console, 'warn').mockImplementation(() => {});
            await createWrapper(() =>
                Promise.reject(Object.assign(new Error('Request failed'), { response: { statusText: 'Forbidden' } })),
            );
            await flushPromises();

            expect(createNotification).toHaveBeenCalledWith(
                expect.objectContaining({
                    variant: 'error',
                    title: 'Request failed',
                    message: 'Forbidden',
                }),
            );
        });
    });
});
