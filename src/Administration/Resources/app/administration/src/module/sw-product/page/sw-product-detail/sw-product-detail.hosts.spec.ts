/**
 * @sw-package inventory
 */
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import type { EntityDetailHost } from 'src/app/composables/hosts/entity-hosts';

type ProductDetailWrapper = VueWrapper<{
    productDetail: EntityDetailHost<'product'>;
    productCriteria: InstanceType<typeof Shopware.Data.Criteria>;
    saveProduct: () => Promise<{ status: string }>;
    savePreferenceUnits: () => Promise<void>;
    loadAll: () => Promise<unknown>;
}>;

/* eslint-disable sw-test-rules/no-vm-access -- hosts are what plugins reach through previousState */

async function createWrapper(save: jest.Mock) {
    const component = await wrapTestComponent('sw-product-detail', { sync: true });
    const product = {
        id: 'product-a',
        active: true,
        isNew: () => false,
        getOrigin: () => ({ active: true }),
    };
    const repository = {
        get: jest.fn().mockResolvedValue(product),
        save,
        hasChanges: jest.fn().mockReturnValue(true),
    };

    const wrapper = shallowMount(component, {
        props: { productId: product.id },
        global: {
            stubs: { 'sw-page': true },
            mocks: { $route: { name: 'sw.product.detail.base', params: { id: product.id } } },
            provide: {
                repositoryFactory: { create: () => repository },
                mediaService: {},
                numberRangeService: {},
                seoUrlService: {},
                systemConfigApiService: {},
                customFieldDataProviderService: {},
                entityValidationService: {},
            },
        },
    }) as unknown as ProductDetailWrapper;

    Object.assign(Shopware.Store.get('swProductDetail'), { product, parentProduct: { active: true } });
    jest.spyOn(wrapper.vm, 'savePreferenceUnits').mockResolvedValue(undefined);
    jest.spyOn(wrapper.vm, 'loadAll').mockResolvedValue(undefined);

    return { wrapper, product };
}

describe('module/sw-product/page/sw-product-detail hosts', () => {
    let createNotification: jest.SpyInstance;

    beforeAll(() => {
        Shopware.Component.override('sw-product-detail', {
            methods: { createdComponent() {} },
        });
    });

    beforeEach(() => {
        Shopware.Store.get('swProductDetail').$reset();
        createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @characterization
     */
    it('loads what a plugin adds to the product criteria', async () => {
        const { wrapper } = await createWrapper(jest.fn());

        wrapper.vm.productDetail.criteria.modify((criteria) => {
            criteria.addAssociation('warehouses');
        });

        expect(wrapper.vm.productCriteria.hasAssociation('warehouses')).toBe(true);
    });

    /**
     * @characterization
     */
    it('saves the product through the save host and refreshes before onSuccess', async () => {
        const { wrapper, product } = await createWrapper(jest.fn().mockResolvedValue(undefined));
        const calls: string[] = [];

        jest.mocked(wrapper.vm.loadAll).mockImplementation(() => {
            calls.push('loadAll');
            return Promise.resolve();
        });
        wrapper.vm.productDetail.save.modify((request) => {
            calls.push(`modify ${request.entity.id}`);
        });
        wrapper.vm.productDetail.save.onSuccess(({ result }) => {
            calls.push(`onSuccess persisted=${String(result.persisted)}`);
        });

        const report = await wrapper.vm.saveProduct();

        expect(report.status).toBe('success');
        expect(calls).toEqual([
            `modify ${product.id}`,
            'loadAll',
            'onSuccess persisted=true',
        ]);
    });

    /**
     * @characterization
     */
    it('lets a plugin replace the save error message', async () => {
        const { wrapper } = await createWrapper(
            jest.fn().mockRejectedValue({ response: { data: { errors: [{ detail: 'Generic' }] } } }),
        );

        wrapper.vm.productDetail.save.onError(() => ({ errorMessage: 'Bundle quantities are invalid.' }));

        const report = await wrapper.vm.saveProduct();

        expect(report.status).toBe('error');
        expect(createNotification).toHaveBeenCalledTimes(1);
        expect(createNotification).toHaveBeenCalledWith({
            variant: 'error',
            title: 'global.default.error',
            message: 'Bundle quantities are invalid.',
        });
    });
});
