/**
 * @sw-package inventory
 */
import { mount } from '@vue/test-utils';

type ProductEntity = { id: string; configuratorSettings: unknown[] };

const repository = {
    get: jest.fn((id: string) => Promise.resolve<ProductEntity>({ id, configuratorSettings: [] })),
    search: jest.fn(() => Promise.resolve([])),
    searchIds: jest.fn(() => Promise.resolve({ total: 1, data: ['property-id'] })),
};

const modals = [
    { modal: 'sw-product-modal-variant-generation', open: '.open-generator' },
    { modal: 'sw-product-modal-delivery', open: '.open-delivery' },
];

function modalStub(name: string) {
    return {
        name,
        props: ['product'],
        emits: ['modal-close', 'configuration-close'],
        template: `
            <div class="${name}">
                <button class="save" @click="$emit('configuration-close')" />
                <button class="close" @click="$emit('modal-close')" />
            </div>`,
    };
}

async function openVariants() {
    const wrapper = mount(await wrapTestComponent('sw-product-detail-variants', { sync: true }), {
        global: {
            provide: {
                feature: { isActive: () => false },
                repositoryFactory: { create: () => repository },
                acl: { can: () => true },
            },
            stubs: {
                'mt-card': { template: '<div><slot name="tabs" /><slot name="grid" /><slot /></div>' },
                'sw-skeleton': true,
                'sw-product-variants-overview': {
                    emits: ['generator-open', 'delivery-open'],
                    template: `
                        <div>
                            <button class="open-generator" @click="$emit('generator-open')" />
                            <button class="open-delivery" @click="$emit('delivery-open')" />
                        </div>`,
                    methods: { getList: () => Promise.resolve() },
                },
                'sw-product-modal-variant-generation': modalStub('sw-product-modal-variant-generation'),
                'sw-product-modal-delivery': modalStub('sw-product-modal-delivery'),
                'sw-product-add-properties-modal': true,
            },
        },
    });
    await flushPromises();

    return wrapper;
}

// The product detail page reloads the product when an app changes it.
async function reloadProduct() {
    const store = Shopware.Store.get('swProductDetail');
    store.loading.product = true;
    await flushPromises();
    store.loading.product = false;
    await flushPromises();
}

describe('src/module/sw-product/view/sw-product-detail-variants with an open modal', () => {
    beforeEach(() => {
        const store = Shopware.Store.get('swProductDetail');
        store.$reset();
        store.product = { id: 'product-id', properties: [] } as unknown as EntitySchema.Entity<'product'>;
    });

    it.each(modals)('should keep the product the $modal edits when the product reloads', async ({ modal, open }) => {
        const wrapper = await openVariants();
        await wrapper.get(open).trigger('click');
        const editedProduct = wrapper.getComponent({ name: modal }).props('product') as ProductEntity;

        await reloadProduct();

        expect(wrapper.getComponent({ name: modal }).props('product')).toBe(editedProduct);
    });

    it.each(modals)('should load the reloaded product once the $modal closes', async ({ modal, open }) => {
        const wrapper = await openVariants();
        await wrapper.get(open).trigger('click');
        await reloadProduct();
        repository.get.mockClear();

        await wrapper.get(`.${modal} .close`).trigger('click');
        await flushPromises();

        expect(repository.get).toHaveBeenCalledTimes(1);
    });

    it('should load the product once when the delivery modal saves after the product reloaded', async () => {
        const wrapper = await openVariants();
        await wrapper.get('.open-delivery').trigger('click');
        await reloadProduct();
        repository.get.mockClear();

        // Saving closes the modal.
        await wrapper.get('.sw-product-modal-delivery .save').trigger('click');
        await flushPromises();

        expect(repository.get).toHaveBeenCalledTimes(1);
    });
});
