/**
 * @sw-package discovery
 */
import initCms from 'src/app/init/cms.init';
import 'src/module/sw-cms/service/cms.service';
import * as cms from '@shopware-ag/meteor-admin-sdk/es/ui/cms';

describe('src/app/init/cms.init.ts', () => {
    const originalRegisterCmsBlock = Shopware.Service('cmsService').registerCmsBlock;

    beforeEach(() => {
        Shopware.Store.get('extensions').extensionsState = {};
        Shopware.Service('cmsService').registerCmsBlock = originalRegisterCmsBlock;
    });

    afterEach(() => {
        Shopware.Service('cmsService').registerCmsBlock = originalRegisterCmsBlock;
    });

    it('should handle cmsRegisterElement', async () => {
        const appName = 'jestapp';
        const mock = jest.fn();

        Shopware.Store.get('extensions').addExtension({
            name: appName,
            baseUrl: '',
            permissions: [],
            version: '1.0.0',
            type: 'app',
            integrationId: '123',
            active: true,
        });

        Shopware.Service('cmsService').registerCmsElement = mock;

        initCms();
        await cms.registerCmsElement({
            name: 'test-element',
            defaultConfig: {},
            label: 'Test Element',
        });

        expect(mock).toHaveBeenCalledWith(
            expect.objectContaining({
                defaultConfig: expect.objectContaining({}),
                label: 'Test Element',
                name: 'test-element',
                component: 'sw-cms-el-location-renderer',
                previewComponent: 'sw-cms-el-preview-location-renderer',
                configComponent: 'sw-cms-el-config-location-renderer',
                appData: {
                    baseUrl: '',
                },
            }),
        );
    });

    it('should not handle cmsRegisterElement if extension is not found', async () => {
        const mock = jest.fn();

        Shopware.Service('cmsService').registerCmsElement = mock;

        initCms();
        await cms.registerCmsElement({
            name: 'test-element',
            defaultConfig: {},
            label: 'Test Element',
        });

        expect(mock).toHaveBeenCalledTimes(0);
    });

    it('should handle cmsRegisterBlock', async () => {
        const appName = 'jestapp';
        const mock = jest.fn();

        Shopware.Store.get('extensions').addExtension({
            name: appName,
            baseUrl: '',
            permissions: [],
            version: '1.0.0',
            type: 'app',
            integrationId: '123',
            active: true,
        });

        Shopware.Service('cmsService').registerCmsBlock = mock;

        initCms();
        await cms.registerCmsBlock({
            name: 'test-block',
            label: 'Test Block',
            category: 'text',
            previewImage: 'https://placehold.co/600x400',
            slotLayout: {
                grid: 'auto / auto auto',
            },
            slots: [{ element: 'test-element' }],
        });

        expect(mock).toHaveBeenCalledWith({
            name: 'app-renderer-test-block',
            label: 'Test Block',
            category: 'text',
            component: 'sw-cms-block-app-renderer',
            previewComponent: 'sw-cms-block-app-preview-renderer',
            previewImage: 'https://placehold.co/600x400',
            appName: 'jestapp',
            slots: {
                'test-element-0': { type: 'test-element' },
            },
            defaultConfig: {
                type: 'app-renderer',
                customFields: {
                    appBlockName: 'test-block',
                    slotLayout: {
                        grid: 'auto / auto auto',
                    },
                },
            },
        });
    });

    it('should handle cmsRegisterBlock with fallback values', async () => {
        const appName = 'jestapp';
        const mock = jest.fn();

        Shopware.Store.get('extensions').addExtension({
            name: appName,
            baseUrl: '',
            permissions: [],
            version: '1.0.0',
            type: 'app',
            integrationId: '123',
            active: true,
        });

        Shopware.Service('cmsService').registerCmsBlock = mock;

        initCms();
        await cms.registerCmsBlock({
            name: 'test-block',
            label: 'Test Block',
            slots: [{ element: 'test-element' }, { element: 'test-element' }],
        });

        expect(mock).toHaveBeenCalledWith({
            name: 'app-renderer-test-block',
            label: 'Test Block',
            category: 'app',
            component: 'sw-cms-block-app-renderer',
            previewComponent: 'sw-cms-block-app-preview-renderer',
            previewImage: undefined,
            appName: 'jestapp',
            slots: {
                'test-element-0': { type: 'test-element' },
                'test-element-1': { type: 'test-element' },
            },
            defaultConfig: {
                type: 'app-renderer',
                customFields: {
                    appBlockName: 'test-block',
                    slotLayout: {
                        grid: undefined,
                    },
                },
            },
        });
    });

    it('should not handle cmsRegisterBlock if extension is not found', async () => {
        const mock = jest.fn();

        Shopware.Service('cmsService').registerCmsBlock = mock;

        initCms();
        await cms.registerCmsBlock({
            name: 'test-block',
            label: 'Test Block',
        });

        expect(mock).toHaveBeenCalledTimes(0);
    });

    it('should keep all registered app blocks under unique registry keys', async () => {
        const cmsService = Shopware.Service('cmsService');
        const originalRegisterCmsBlock = cmsService.registerCmsBlock;
        const registry = cmsService.getCmsBlockRegistry();

        Shopware.Store.get('extensions').addExtension({
            name: 'jestapp',
            baseUrl: '',
            permissions: [],
            version: '1.0.0',
            type: 'app',
            integrationId: '123',
            active: true,
        });

        try {
            initCms();

            await cms.registerCmsBlock({
                name: 'probe-block-one',
                label: 'Probe block ONE',
                category: 'text',
                slots: [{ element: 'text' }],
            });
            await cms.registerCmsBlock({
                name: 'probe-block-two',
                label: 'Probe block TWO',
                category: 'text',
                slots: [{ element: 'text' }],
            });
            await cms.registerCmsBlock({
                name: 'probe-block-three',
                label: 'Probe block THREE',
                category: 'text',
                slots: [{ element: 'text' }],
            });

            expect(registry['app-renderer']).toEqual(
                expect.objectContaining({
                    name: 'app-renderer',
                    hidden: true,
                }),
            );
            expect(registry['app-renderer-probe-block-one']).toEqual(
                expect.objectContaining({
                    name: 'app-renderer-probe-block-one',
                    label: 'Probe block ONE',
                    defaultConfig: expect.objectContaining({
                        type: 'app-renderer',
                        customFields: expect.objectContaining({
                            appBlockName: 'probe-block-one',
                        }),
                    }),
                }),
            );
            expect(registry['app-renderer-probe-block-two']).toEqual(
                expect.objectContaining({
                    name: 'app-renderer-probe-block-two',
                    label: 'Probe block TWO',
                    defaultConfig: expect.objectContaining({
                        type: 'app-renderer',
                        customFields: expect.objectContaining({
                            appBlockName: 'probe-block-two',
                        }),
                    }),
                }),
            );
            expect(registry['app-renderer-probe-block-three']).toEqual(
                expect.objectContaining({
                    name: 'app-renderer-probe-block-three',
                    label: 'Probe block THREE',
                    defaultConfig: expect.objectContaining({
                        type: 'app-renderer',
                        customFields: expect.objectContaining({
                            appBlockName: 'probe-block-three',
                        }),
                    }),
                }),
            );
        } finally {
            cmsService.registerCmsBlock = originalRegisterCmsBlock;
            delete registry['app-renderer'];
            delete registry['app-renderer-probe-block-one'];
            delete registry['app-renderer-probe-block-two'];
            delete registry['app-renderer-probe-block-three'];
        }
    });
});
