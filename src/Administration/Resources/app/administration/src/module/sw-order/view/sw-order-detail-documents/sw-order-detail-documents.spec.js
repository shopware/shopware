/**
 * @sw-package after-sales
 */

import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { deprecations } from 'test/_helper_/deprecations';

const orderMock = {
    id: 'order-id',
    documents: [],
};

/**
 * Renders the documents view the way an extension override does that wires the
 * loading of the document card to `onUpdateLoading`.
 */
const templateWiringCardLoading =
    '<sw-order-document-card :order="order" @document-save="saveAndReload" @update-loading="onUpdateLoading" />';

async function createWrapper({ provide = {}, template = null } = {}) {
    const component = await wrapTestComponent('sw-order-detail-documents', { sync: true });

    return mount(template ? { ...component, template } : component, {
        global: {
            stubs: {
                'mt-banner': {
                    name: 'mt-banner',
                    props: ['variant'],
                    template: '<div class="mt-banner"><slot /></div>',
                },
                'sw-order-document-card': {
                    props: ['order'],
                    emits: ['document-save', 'update-loading'],
                    template: '<button class="sw-order-document-card" @click="$emit(\'update-loading\', true)"></button>',
                },
            },
            provide,
            mocks: {
                $t: (key) => key,
            },
        },
    });
}

describe('src/module/sw-order/view/sw-order-detail-documents', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        Shopware.Store.get('swOrderDetail').$reset();
        Shopware.Store.get('swOrderDetail').order = orderMock;
    });

    afterEach(() => {
        Shopware.Component.getOverrideRegistry().delete('sw-order-detail-documents');
    });

    it('should render the document card', async () => {
        const wrapper = await createWrapper();
        const documentCard = wrapper.getComponent('.sw-order-document-card');

        expect(documentCard.props('order')).toStrictEqual(orderMock);
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should render the save warning banner while editing', async () => {
        Shopware.Store.get('swOrderDetail').editing = true;

        const wrapper = await createWrapper();
        const banner = wrapper.get('.sw-order-detail-documents__save-warning');

        expect(banner.text()).toBe('sw-order.documentTab.tooltipSaveBeforeCreateDocument');
        expect(wrapper.getComponent({ name: 'mt-banner' }).props('variant')).toBe('attention');
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the legacy sw-tabs path of the order detail page.
    it.deprecated('v6.8.0.0')(
        'should not render the save warning banner while editing on the legacy sw-tabs path',
        async () => {
            Shopware.Store.get('swOrderDetail').editing = true;

            const wrapper = await createWrapper();

            expect(wrapper.find('.sw-order-detail-documents__save-warning').exists()).toBe(false);
        },
    );

    it.activeFeatureFlags(['v6.8.0.0'])('should not render the save warning banner when not editing', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-order-detail-documents__save-warning').exists()).toBe(false);
    });

    describe('core use of the deprecated isV68Active', () => {
        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `isV68Active`.
         */
        it.deprecated('v6.8.0.0')('applies an override of isV68Active without reporting it', async () => {
            Shopware.Feature.silence('V6_8_0_0', () =>
                Shopware.Component.override('sw-order-detail-documents', {
                    computed: {
                        isV68Active() {
                            this.$super('isV68Active');

                            return true;
                        },
                    },
                }),
            );
            Shopware.Store.get('swOrderDetail').editing = true;

            const wrapper = await createWrapper();

            expect(wrapper.find('.sw-order-detail-documents__save-warning').exists()).toBe(true);
            expect(deprecations).not.toHaveTriggered('sw-order-detail-documents.');
        });
    });

    describe('use of the deprecated loading callback of sw-order-detail', () => {
        /**
         * An extension that wires `onUpdateLoading` to the document card got the deprecation of
         * `sw-order-detail.onUpdateLoading()`, although it uses no deprecated API itself.
         * @regression
         * @see https://github.com/shopware/shopware/issues/23086
         * @deprecated tag:v6.8.0 - Test will be removed together with the `swOrderDetailOnLoadingChange` provide of `sw-order-detail`.
         */
        it.deprecated('v6.8.0.0')('reports its loading to the order page without reporting the deprecation', async () => {
            const onUpdateLoading = jest.fn(() => {
                Shopware.Feature.triggerDeprecationOrThrow(
                    'V6_8_0_0',
                    'sw-order-detail.onUpdateLoading() is deprecated. Use loading.order instead.',
                );
            });
            const wrapper = await createWrapper({
                provide: { swOrderDetailOnLoadingChange: onUpdateLoading },
                template: templateWiringCardLoading,
            });

            await wrapper.get('.sw-order-document-card').trigger('click');

            expect(onUpdateLoading.mock.calls).toEqual([[true]]);
            expect(deprecations).not.toHaveTriggered('sw-order-detail.onUpdateLoading() is deprecated');
        });
    });

    /**
     * @characterization
     */
    it.activeFeatureFlags(['v6.8.0.0'])('puts the order into loading on a loading update', async () => {
        const wrapper = await createWrapper({ template: templateWiringCardLoading });

        await wrapper.get('.sw-order-document-card').trigger('click');

        expect(Shopware.Store.get('swOrderDetail').loading.order).toBe(true);
    });
});
