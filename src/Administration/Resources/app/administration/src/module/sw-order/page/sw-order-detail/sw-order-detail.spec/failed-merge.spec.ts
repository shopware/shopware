/**
 * @sw-package checkout
 */
import { config, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';

const mergeError = Object.assign(new Error('Conflict'), {
    response: { data: { errors: [{ code: 'CHECKOUT__ORDER_VERSION_OUTDATED' }] } },
});

function createOrder(id: string, versionId: string) {
    return { id, versionId, lineItems: [{ id: 'line-item', type: 'custom' }], deliveries: [] };
}

function createOrderRepository() {
    return {
        createVersion: jest.fn((orderId: string) => Promise.resolve({ versionId: `${orderId}-draft` })),
        deleteVersion: jest.fn(() => Promise.resolve()),
        deleteVersionWithKeepalive: jest.fn(() => Promise.resolve()),
        get: jest.fn((orderId: string, versionContext: { versionId: string }) =>
            Promise.resolve(createOrder(orderId, versionContext.versionId)),
        ),
        hasChanges: () => false,
        mergeVersion: jest.fn(() => Promise.reject(mergeError)),
        save: jest.fn(() => Promise.resolve()),
    };
}

async function createWrapper(orderRepository: ReturnType<typeof createOrderRepository>) {
    delete config.global.mocks.$router;
    delete config.global.mocks.$route;

    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            {
                name: 'sw.order.detail',
                path: '/sw/order/detail/:id',
                component: await wrapTestComponent('sw-order-detail', { sync: true }),
                props: (route) => ({ orderId: route.params.id }),
                meta: { $module: { routes: { detail: { children: [] } } } },
                children: [
                    {
                        name: 'sw.order.detail.general',
                        path: 'general',
                        component: {
                            emits: ['save-and-reload'],
                            template: `<button @click="$emit('save-and-reload')">Edit order</button>`,
                        },
                    },
                ],
            },
        ],
    });

    await router.push('/sw/order/detail/order-a/general');

    const wrapper = mount(
        { template: '<router-view />' },
        {
            global: {
                plugins: [router],
                stubs: {
                    'sw-page': {
                        template: `
                            <div class="sw-page">
                                <slot name="smart-bar-actions"></slot>
                                <slot name="content"></slot>
                            </div>`,
                    },
                    'sw-button-process': await wrapTestComponent('sw-button-process', { sync: true }),
                    'sw-card-view': {
                        template: '<div class="sw-card-view"><slot></slot></div>',
                    },
                    'sw-order-leave-page-modal': true,
                    'sw-order-save-changes-beforehand-modal': true,
                    'sw-extension-component-section': true,
                    'sw-skeleton': true,
                },
                provide: {
                    acl: { can: () => true },
                    repositoryFactory: {
                        create: () => orderRepository,
                    },
                    orderService: {},
                },
            },
        },
    );
    await flushPromises();

    return { wrapper, router };
}

async function clickButton(wrapper: VueWrapper, label: string): Promise<void> {
    const button = wrapper.findAll('button').find((element) => element.text() === label);

    if (!button) {
        throw new Error(`No button labelled "${label}"`);
    }

    await button.trigger('click');
    await flushPromises();
}

/**
 * After a failed merge the page dropped its version, so the next edit changed the live order right away.
 * @regression
 * @see https://github.com/shopware/shopware/issues/24717
 */
describe('src/module/sw-order/page/sw-order-detail failed merge', () => {
    beforeEach(() => {
        Shopware.Store.get('swOrderDetail').$reset();
    });

    /** @regression */
    it('shows the error and reads the saved edits again', async () => {
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const orderRepository = createOrderRepository();
        const { wrapper } = await createWrapper(orderRepository);

        await clickButton(wrapper, 'global.default.save');

        expect(createNotification).toHaveBeenCalledWith(
            expect.objectContaining({
                message: 'sw-order.detail.messageSaveError: global.error-codes.CHECKOUT__ORDER_VERSION_OUTDATED',
            }),
        );
        expect(orderRepository.get).toHaveBeenCalledTimes(2);
        expect(orderRepository.get).toHaveBeenLastCalledWith('order-a', { versionId: 'order-a-draft' }, expect.anything());
        expect(wrapper.text()).toContain('sw-order.detail.textUnsavedOrderWarning');
    });

    /** @regression */
    it('writes the next edit to the version and not to the live order', async () => {
        const orderRepository = createOrderRepository();
        const { wrapper } = await createWrapper(orderRepository);

        await clickButton(wrapper, 'global.default.save');
        await clickButton(wrapper, 'Edit order');

        expect(orderRepository.save).toHaveBeenCalledTimes(2);
        expect(orderRepository.save).toHaveBeenLastCalledWith(expect.anything(), { versionId: 'order-a-draft' });
    });

    /** @regression */
    it('discards the version when the edits are cancelled', async () => {
        const orderRepository = createOrderRepository();
        const { wrapper } = await createWrapper(orderRepository);

        await clickButton(wrapper, 'global.default.save');
        await clickButton(wrapper, 'global.default.cancel');

        expect(orderRepository.deleteVersion).toHaveBeenCalledWith('order-a', 'order-a-draft');
        expect(orderRepository.createVersion).toHaveBeenCalledTimes(2);
        expect(wrapper.text()).not.toContain('sw-order.detail.textUnsavedOrderWarning');
    });

    /** @regression */
    it('discards the version when the page is left', async () => {
        const orderRepository = createOrderRepository();
        const { wrapper } = await createWrapper(orderRepository);

        await clickButton(wrapper, 'global.default.save');
        wrapper.unmount();

        expect(orderRepository.deleteVersion).toHaveBeenCalledWith('order-a', 'order-a-draft');
    });

    /** @regression */
    it('starts a new version when the error came after the merge', async () => {
        const orderRepository = createOrderRepository();
        const { wrapper } = await createWrapper(orderRepository);
        // The merge deleted the version, so the API returns the live order
        orderRepository.get.mockResolvedValueOnce(createOrder('order-a', 'live'));
        orderRepository.createVersion.mockResolvedValueOnce({ versionId: 'new-draft' });

        await clickButton(wrapper, 'global.default.save');

        expect(wrapper.text()).not.toContain('sw-order.detail.textUnsavedOrderWarning');

        await clickButton(wrapper, 'Edit order');

        expect(orderRepository.save).toHaveBeenLastCalledWith(expect.anything(), { versionId: 'new-draft' });
    });

    /** @regression */
    it('does not touch the order the user switched to in the meantime', async () => {
        const orderRepository = createOrderRepository();
        const { wrapper, router } = await createWrapper(orderRepository);
        let rejectMerge: (error: unknown) => void = () => {};
        orderRepository.mergeVersion.mockImplementationOnce(
            () =>
                new Promise((resolve, reject) => {
                    rejectMerge = reject;
                }),
        );
        let resolveVersion: (context: { versionId: string }) => void = () => {};

        await clickButton(wrapper, 'global.default.save');
        orderRepository.createVersion.mockImplementationOnce(
            () =>
                new Promise((resolve) => {
                    resolveVersion = resolve;
                }),
        );
        await router.push('/sw/order/detail/order-b/general');
        rejectMerge(mergeError);
        await flushPromises();
        resolveVersion({ versionId: 'order-b-draft' });
        await flushPromises();

        expect(orderRepository.get).toHaveBeenCalledTimes(2);
        expect(orderRepository.get).toHaveBeenLastCalledWith('order-b', { versionId: 'order-b-draft' }, expect.anything());
        expect(wrapper.text()).not.toContain('sw-order.detail.textUnsavedOrderWarning');
    });

    /** @regression */
    it('leaves it to an extension that takes the version back itself', async () => {
        Shopware.Component.override('sw-order-detail', {
            methods: {
                onError(this: { hasNewVersionId: boolean }) {
                    Shopware.Store.get('swOrderDetail').versionContext = {
                        versionId: 'extension-draft',
                    } as typeof Shopware.Context.api;
                    this.hasNewVersionId = true;
                },
            },
        });
        const orderRepository = createOrderRepository();
        const { wrapper } = await createWrapper(orderRepository);

        await clickButton(wrapper, 'global.default.save');
        await clickButton(wrapper, 'Edit order');

        expect(orderRepository.save).toHaveBeenLastCalledWith(expect.anything(), { versionId: 'extension-draft' });
    });
});
