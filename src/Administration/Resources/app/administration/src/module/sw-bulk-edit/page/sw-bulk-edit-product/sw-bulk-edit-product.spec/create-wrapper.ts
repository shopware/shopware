/**
 * @sw-package inventory
 */
/* eslint-disable @typescript-eslint/no-unsafe-assignment, @typescript-eslint/no-explicit-any -- the page is plain JavaScript and the mocks return untyped values */
import { config, mount } from '@vue/test-utils';
import { createRouter, createWebHashHistory } from 'vue-router';
import type { RouteRecordRaw } from 'vue-router';

type RouteParams = { parentId: string; includesDigital?: string };

/** @private */
export type ProductRepositoryMock = {
    create: () => unknown;
    get: (id: string) => Promise<unknown>;
    searchIds: (...args: unknown[]) => Promise<unknown>;
};

/**
 * The changes the last bulk edit sent to the handler.
 *
 * @private
 */
export const sent: { changes: unknown[] } = { changes: [] };

let routes: RouteRecordRaw[] | null = null;

async function getRoutes(): Promise<RouteRecordRaw[]> {
    if (routes) {
        return routes;
    }

    const meta = { $module: { title: 'sw-bulk-edit-product.general.mainMenuTitle' } };
    const saveStep = async (name: string, component: string) => ({
        name: `sw.bulk.edit.product.save.${name}`,
        path: name,
        component: await wrapTestComponent(component, { sync: true }),
        meta,
    });

    routes = [
        { name: 'sw.product.detail.variants', path: '/:id?/variants' },
        {
            name: 'sw.bulk.edit.product',
            path: '/index/:parentId?/:includesDigital?',
            meta,
            children: [
                {
                    name: 'sw.bulk.edit.product.save',
                    path: 'save',
                    component: await wrapTestComponent('sw-bulk-edit-save-modal', { sync: true }),
                    meta,
                    redirect: { name: 'sw.bulk.edit.product.save.confirm' },
                    children: [
                        await saveStep('confirm', 'sw-bulk-edit-save-modal-confirm'),
                        await saveStep('process', 'sw-bulk-edit-save-modal-process'),
                        await saveStep('success', 'sw-bulk-edit-save-modal-success'),
                        await saveStep('error', 'sw-bulk-edit-save-modal-error'),
                    ],
                },
            ],
        },
    ] as RouteRecordRaw[];

    return routes;
}

function createProductRepository(product: Record<string, unknown>): ProductRepositoryMock {
    return {
        create: () => ({ isNew: () => true, ...product }),
        get: () => Promise.resolve(product),
        searchIds: () => Promise.resolve({ total: 1, data: ['product-1'] }),
    };
}

function createRepositoryFactory(productRepository: ProductRepositoryMock) {
    return {
        create: (entity: string) => {
            if (entity === 'product') {
                return productRepository;
            }

            if (entity === 'currency') {
                return {
                    search: () => Promise.resolve([{ id: 'currencyId1', isSystemDefault: true }]),
                    get: () => Promise.resolve({ id: '' }),
                };
            }

            if (entity === 'product_price') {
                return {
                    search: () => Promise.resolve([]),
                    get: () => Promise.resolve(null),
                    create: () => ({ id: Shopware.Utils.createId(), isNew: () => true }),
                };
            }

            return {
                search: () => Promise.resolve([]),
                get: () => Promise.resolve(null),
            };
        },
    };
}

/**
 * Mounts the product bulk edit page with the Documents card rendered by the real change-type renderer,
 * the save modal routes in place and every other card stubbed.
 *
 * @private
 */
export default async function createWrapper({
    product = {},
    params = { parentId: 'null', includesDigital: '0' },
    productRepository = createProductRepository(product),
}: {
    product?: Record<string, unknown>;
    params?: RouteParams;
    productRepository?: ProductRepositoryMock;
} = {}) {
    sent.changes = [];

    jest.spyOn(Shopware.Service('userConfigService'), 'search').mockResolvedValue({
        data: { 'measurement.preferenceUnits': { length: 'mm', weight: 'kg' } },
    });
    jest.spyOn(Shopware.Service('userConfigService'), 'upsert').mockResolvedValue(undefined);

    delete config.global.mocks.$router;
    delete config.global.mocks.$route;

    const router = createRouter({ history: createWebHashHistory(), routes: await getRoutes() });
    await router.push({ name: 'sw.bulk.edit.product', params });
    await router.isReady();

    Shopware.Store.get('swProductDetail').$reset();
    Shopware.Store.get('swProductDetail').product = product as any;

    return mount(await wrapTestComponent('sw-bulk-edit-product', { sync: true }), {
        attachTo: document.body,
        global: {
            plugins: [router],
            stubs: {
                'sw-page': await wrapTestComponent('sw-page'),
                'sw-card-view': await wrapTestComponent('sw-card-view'),
                'sw-container': await wrapTestComponent('sw-container'),
                'sw-button-process': await wrapTestComponent('sw-button-process'),
                'sw-bulk-edit-change-type-field-renderer': await wrapTestComponent(
                    'sw-bulk-edit-change-type-field-renderer',
                ),
                'sw-bulk-edit-change-type': await wrapTestComponent('sw-bulk-edit-change-type'),
                'sw-bulk-edit-save-modal': await wrapTestComponent('sw-bulk-edit-save-modal'),
                'sw-bulk-edit-form-field-renderer': true,
                'sw-bulk-edit-custom-fields': true,
                'sw-bulk-edit-product-description': true,
                'sw-bulk-edit-product-documents': true,
                'sw-bulk-edit-product-media': true,
                'sw-bulk-edit-product-visibility': true,
                'sw-inheritance-switch': true,
                'sw-inherit-wrapper': true,
                'sw-price-field': true,
                'sw-single-select': true,
                'sw-entity-single-select': true,
                'sw-entity-multi-select': true,
                'sw-text-field': true,
                'sw-switch-field-deprecated': true,
                'sw-product-detail-context-prices': true,
                'sw-product-properties': true,
                'sw-product-variant-info': true,
                'sw-category-tree-field': true,
                'sw-custom-field-set-renderer': true,
                'sw-language-switch': true,
                'sw-search-bar': true,
                'sw-notification-center': true,
                'sw-help-center': true,
                'sw-help-center-v2': true,
                'sw-help-text': true,
                'sw-app-actions': true,
                'sw-app-topbar-button': true,
                'sw-app-topbar-sidebar': true,
                'sw-error-summary': true,
                'sw-ai-copilot-badge': true,
                'sw-context-button': true,
                'sw-extension-component-section': true,
                'sw-loader': true,
                'sw-loader-deprecated': true,
                'sw-label': true,
                'sw-maintain-currencies-modal': true,
                'sw-media-collapse': true,
                'sw-tabs': true,
                'mt-loader': true,
                'mt-tabs': true,
            },
            provide: {
                bulkEditApiFactory: {
                    getHandler: () => ({
                        hasVariantDocumentCopies: () => Promise.resolve(true),
                        bulkEdit: (selectedIds: string[], changes: unknown[]) => {
                            sent.changes = changes;

                            return selectedIds.length
                                ? Promise.resolve({ data: {} })
                                : Promise.reject(new Error('No products'));
                        },
                    }),
                },
                repositoryFactory: createRepositoryFactory(productRepository),
                customFieldDataProviderService: { getCustomFieldSets: () => Promise.resolve([]) },
                validationService: {},
                orderDocumentApiService: { create: () => Promise.resolve(), download: () => Promise.resolve() },
                documentV2Service: {},
                shortcutService: { startEventListener: () => {}, stopEventListener: () => {} },
                syncService: {},
            },
        },
    });
}
