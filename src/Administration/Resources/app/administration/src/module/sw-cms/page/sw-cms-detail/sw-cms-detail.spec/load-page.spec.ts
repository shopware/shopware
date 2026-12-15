/**
 * @sw-package discovery
 */
import { shallowMount } from '@vue/test-utils';
import { routerKey } from 'vue-router';
import EntityCollection from 'src/core/data/entity-collection.data';
import type { Extension } from 'src/app/store/extensions.store';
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
                [routerKey]: { push: routerPush },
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
     */
    describe('a layout that cannot be loaded', () => {
        /** @characterization */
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

        /** @characterization */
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

    describe('the shown version', () => {
        const layoutInVersion = (versionId: string) => () =>
            Promise.resolve({ id: 'layout-id', type: 'landingpage', versionId, sections: [] });

        /** @characterization */
        it('reports the live version of a layout as live', async () => {
            const wrapper = await createWrapper(layoutInVersion('0fa91ce3e96a4bc2be4bd9ce752c3425'));
            await flushPromises();

            // eslint-disable-next-line sw-test-rules/no-vm-access -- nothing renders it, the editor's change handling reads it
            expect(wrapper.vm.isLiveVersion).toBe(true);
        });

        /** @characterization */
        it('reports a draft version of a layout as not live', async () => {
            const wrapper = await createWrapper(layoutInVersion('draft-version-id'));
            await flushPromises();

            // eslint-disable-next-line sw-test-rules/no-vm-access -- nothing renders it, the editor's change handling reads it
            expect(wrapper.vm.isLiveVersion).toBe(false);
        });
    });

    describe('a layout changed by an app', () => {
        const copilot: Extension = { name: 'SwagCopilot', baseUrl: '', permissions: {}, type: 'app' };
        let serverText: string;

        /** One text element in one block of one section, as the server stores it. */
        const storedLayout = (versionId: string) => () =>
            Promise.resolve({
                id: 'layout-id',
                type: 'landingpage',
                versionId,
                sections: new EntityCollection('', 'cms_section', Shopware.Context.api, null, [
                    {
                        id: 'section-id',
                        blocks: new EntityCollection('', 'cms_block', Shopware.Context.api, null, [
                            {
                                id: 'block-id',
                                slots: new EntityCollection('', 'cms_slot', Shopware.Context.api, null, [
                                    { id: 'slot-id', config: { content: { value: serverText } } },
                                ]),
                            },
                        ]),
                    },
                ]),
            });

        async function openLayout(versionId = Shopware.Context.api.liveVersionId) {
            serverText = 'Summer sale';
            await createWrapper(storedLayout(versionId));
            await flushPromises();
        }

        // The server reports a change to a slot, block or section as a change to its layout, too.
        async function reportLayoutChange(operation: 'upsert' | 'delete') {
            Shopware.Service('entityChangeService').publish(
                [{ entity: 'cms_page', ids: ['layout-id'], operation }],
                copilot,
            );
            await flushPromises();
        }

        function shownText() {
            return Shopware.Utils.get(
                Shopware.Store.get('cmsPage').currentPage,
                'sections[0].blocks[0].slots[0].config.content.value',
            );
        }

        /** @characterization */
        it('reloads the layout and shows the changed element', async () => {
            await openLayout();

            serverText = 'Winter sale';
            await reportLayoutChange('upsert');

            expect(shownText()).toBe('Winter sale');
        });
    });
});
