/**
 * @sw-package checkout
 */
import { config, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { deprecations } from 'test/_helper_/deprecations';

/**
 * Mounts `sw-order-detail` behind a real router, with an order view that shows the editing state it receives
 * and emits the events of the order views, and a language switch that emits its change.
 */
async function createWrapper(): Promise<VueWrapper> {
    delete config.global.mocks.$router;
    delete config.global.mocks.$route;

    const orderView = {
        props: {
            isEditing: {
                type: Boolean,
                required: false,
                default: undefined,
            },
        },
        emits: ['loading-change', 'editing-change', 'created-by-id-change'],
        template: `
            <div class="order-view">
                <span class="order-view__editing">{{ isEditing }}</span>
                <button @click="$emit('loading-change', true)">Load</button>
                <button @click="$emit('editing-change', true)">Edit</button>
                <button @click="$emit('created-by-id-change', 'user-id')">Change creator</button>
            </div>`,
    };

    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            {
                name: 'sw.order.detail',
                path: '/sw/order/detail/:id',
                component: await wrapTestComponent('sw-order-detail', { sync: true }),
                props: (route) => ({ orderId: route.params.id }),
                meta: { $module: { routes: { detail: { children: [] } } } },
                children: [{ name: 'sw.order.detail.general', path: 'general', component: orderView }],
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
                                <slot name="language-switch"></slot>
                                <slot name="content"></slot>
                            </div>`,
                    },
                    'sw-language-switch': {
                        emits: ['on-change'],
                        template: `<button @click="$emit('on-change', 'language-id')">Switch language</button>`,
                    },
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
                        create: () => ({
                            createVersion: (orderId: string) => Promise.resolve({ versionId: `${orderId}-draft` }),
                            deleteVersion: () => Promise.resolve(),
                            deleteVersionWithKeepalive: () => Promise.resolve(),
                            get: (orderId: string) => Promise.resolve({ id: orderId, lineItems: [] }),
                            hasChanges: () => false,
                        }),
                    },
                    orderService: {},
                },
            },
        },
    );
    await flushPromises();

    return wrapper;
}

/**
 * Clicks the button with the given label and waits until the page has handled it.
 */
async function clickButton(wrapper: VueWrapper, label: string): Promise<void> {
    const button = wrapper.findAll('button').find((element) => element.text() === label);

    if (!button) {
        throw new Error(`No button labelled "${label}"`);
    }

    await button.trigger('click');
    await flushPromises();
}

describe('src/module/sw-order/page/sw-order-detail order view events', () => {
    beforeEach(() => {
        Shopware.Store.get('swOrderDetail').$reset();
    });

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with `onUpdateLoading()`, `onUpdateEditing()` and `updateCreatedById()`.
     */
    it.deprecated('v6.8.0.0')('reports the loading, editing and creator events of an order view', async () => {
        const wrapper = await createWrapper();

        await clickButton(wrapper, 'Edit');
        await clickButton(wrapper, 'Change creator');

        expect(wrapper.find('.order-view__editing').text()).toBe('true');

        await clickButton(wrapper, 'Load');

        expect(wrapper.find('.order-view').isVisible()).toBe(false);
        expect(deprecations).toHaveTriggered('sw-order-detail.onUpdateEditing() is deprecated. Use editing instead.');
        expect(deprecations).toHaveTriggered('sw-order-detail.updateCreatedById() is deprecated');
        expect(deprecations).toHaveTriggered('sw-order-detail.onUpdateLoading() is deprecated. Use loading.order instead.');
    });

    /**
     * @characterization
     */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'leaves the loading and editing state to the store when the language switches or the order view emits events',
        async () => {
            const wrapper = await createWrapper();

            await clickButton(wrapper, 'Switch language');
            await clickButton(wrapper, 'Edit');
            await clickButton(wrapper, 'Load');

            expect(wrapper.find('.order-view__editing').text()).toBe('');
            expect(wrapper.find('.order-view').isVisible()).toBe(true);
            expect(Shopware.Store.get('swOrderDetail').loading.order).toBe(false);
        },
    );

    describe('core use of the deprecated onChangeLanguage() member', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-order-detail');
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `onChangeLanguage()`.
         */
        it.deprecated('v6.8.0.0')('runs an override of onChangeLanguage() when the language switches', async () => {
            const onChangeLanguage = jest.fn();
            Shopware.Feature.silence('V6_8_0_0', () =>
                Shopware.Component.override('sw-order-detail', {
                    methods: {
                        onChangeLanguage(this: { $super: (name: string, ...args: unknown[]) => void }, languageId: string) {
                            onChangeLanguage(languageId);
                            this.$super('onChangeLanguage', languageId);
                        },
                    },
                }),
            );
            const wrapper = await createWrapper();

            await clickButton(wrapper, 'Switch language');

            expect(onChangeLanguage).toHaveBeenCalledWith('language-id');
            expect(deprecations).not.toHaveTriggered('sw-order-detail.onChangeLanguage() is deprecated');
        });
    });
});
