/**
 * @sw-package inventory
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import type { ProductStorefrontUrls } from '../../../service/product-storefront-url.api.service';

/**
 * @private
 */
export const productStorefrontUrlApiService = { fetchProductUrls: jest.fn() };

/**
 * @private
 */
export function domain(overrides: Record<string, unknown> = {}): Entity<'sales_channel_domain'> {
    return {
        id: 'domain-id',
        url: 'https://shop.test',
        languageId: 'english-id',
        language: { name: 'English' },
        ...overrides,
    } as unknown as Entity<'sales_channel_domain'>;
}

/**
 * @private
 */
export function salesChannel({ id = 'sales-channel-id', ...overrides }: Record<string, unknown> = {}) {
    return {
        id,
        name: 'Storefront',
        translated: { name: 'Storefront' },
        typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
        active: true,
        maintenance: false,
        domains: [domain()],
        ...overrides,
    } as unknown as Entity<'sales_channel'>;
}

/**
 * @private
 */
export function storefrontSalesChannel(overrides: Partial<ProductStorefrontUrls> = {}): ProductStorefrontUrls {
    return {
        reachable: true,
        domains: [
            {
                id: 'domain-id',
                url: 'https://shop.test',
                languageId: 'english-id',
                productUrl: 'https://shop.test/Shirt/SW10000',
            },
        ],
        ...overrides,
    };
}

function entity(origin: Record<string, unknown>, draft: Record<string, unknown> = {}): Entity<'product'> {
    return { ...origin, ...draft, getOrigin: () => origin } as unknown as Entity<'product'>;
}

/**
 * @private
 */
export default async function createWrapper({
    salesChannels = [salesChannel()] as Entity<'sales_channel'>[] | null,
    loadStorefronts = (): Promise<unknown> => Promise.resolve([salesChannel()]),
    loadedSalesChannel = storefrontSalesChannel() as ProductStorefrontUrls | null,
    loadProductUrls = (): Promise<unknown> => Promise.resolve(loadedSalesChannel),
    product = {} as Record<string, unknown>,
    productDraft = {} as Record<string, unknown>,
    parentProduct = null as Record<string, unknown> | null,
    parentProductDraft = {} as Record<string, unknown>,
    canReadConfig = true,
    hideCloseoutProducts = true,
    availableVariants = 0,
    hasUnsavedChanges = false,
} = {}) {
    productStorefrontUrlApiService.fetchProductUrls = jest.fn(loadProductUrls);
    const repository = {
        search: jest.fn(loadStorefronts),
        searchIds: jest.fn().mockResolvedValue({
            total: availableVariants,
            data: Array.from({ length: availableVariants }, (_, index) => `variant-${index}`),
        }),
    };
    const repositoryFactory = { create: jest.fn(() => repository) };
    const systemConfigApiService = {
        getValues: jest.fn().mockResolvedValue({ 'core.listing.hideCloseoutProductsWhenOutOfStock': hideCloseoutProducts }),
    };

    const wrapper = mount(await wrapTestComponent('sw-product-open-in-storefront-modal', { sync: true }), {
        props: {
            product: entity({ id: 'product-id', active: true, childCount: 0, ...product }, productDraft),
            parentProduct: parentProduct && entity({ id: 'parent-id', ...parentProduct }, parentProductDraft),
            productName: 'Shirt',
            salesChannels,
            hasUnsavedChanges,
        },
        global: {
            stubs: {
                'mt-modal-root': {
                    name: 'mt-modal-root',
                    props: ['isOpen'],
                    emits: ['change'],
                    template:
                        '<div v-if="isOpen"><slot /><button class="mt-modal-root__dismiss" @click="$emit(\'change\', false)" /></div>',
                },
                'mt-modal': {
                    name: 'mt-modal',
                    props: ['title', 'subtitle'],
                    template: '<div><slot /><slot name="footer" /></div>',
                },
                'mt-modal-close': {
                    template: '<button class="mt-modal-close"><slot /></button>',
                },
            },
            mocks: {
                $t: (key: string, params?: Record<string, string>) => [key, ...Object.values(params ?? {})].join(' '),
            },
            provide: {
                acl: { can: (privilege: string) => privilege !== 'system_config:read' || canReadConfig },
                repositoryFactory,
                systemConfigApiService,
                productStorefrontUrlApiService,
            },
        },
    });
    await flushPromises();

    return { wrapper, repository, repositoryFactory, systemConfigApiService };
}

/**
 * @private
 */
export async function select(wrapper: VueWrapper, salesChannelId: string | null) {
    await wrapper.setData({ selectedSalesChannelId: salesChannelId });
    await flushPromises();
}

/**
 * @private
 */
export function failingReasons(wrapper: VueWrapper): string[] {
    return wrapper.findAll('.sw-product-open-in-storefront-modal__check').map((check) => check.text());
}

/**
 * @private
 */
export function openingLoader(wrapper: VueWrapper) {
    return wrapper.find('.sw-product-open-in-storefront-modal__loader');
}

/**
 * @private
 */
export function domainSkeletons(wrapper: VueWrapper) {
    return wrapper.findAll('.sw-product-open-in-storefront-modal__domain-skeleton');
}

/**
 * @private
 */
export const unreachable = { loadedSalesChannel: storefrontSalesChannel({ reachable: false }) };
