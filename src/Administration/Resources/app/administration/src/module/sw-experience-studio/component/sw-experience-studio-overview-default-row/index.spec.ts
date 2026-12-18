/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

function item(overrides: Partial<ContentSystemLayoutOverviewItem> = {}): ContentSystemLayoutOverviewItem {
    return {
        id: 'product-detail-wide',
        name: 'Product Detail Wide',
        kind: 'product',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: 68,
        assignedCount: 68,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
        ...overrides,
    };
}

const MAKE_DEFAULT = '.sw-experience-studio-overview-default-row__make-default';
const MODAL = '.default-modal';
const LOCKED = 'sw-experience-studio.overview.default.locked';

async function createWrapper(props: { item?: ContentSystemLayoutOverviewItem; label?: string; allowChange?: boolean }) {
    return mount(await wrapTestComponent('sw-experience-studio-overview-default-row', { sync: true }), {
        props: { item: item(), label: 'sw-experience-studio.overview.default.none', allowChange: true, ...props },
        attachTo: document.body,
        global: {
            stubs: {
                'mt-button': { template: '<button type="button"><slot /></button>' },
                // The modal names its template, and its buttons emit what it can emit.
                'sw-experience-studio-overview-default-modal': {
                    props: ['item'],
                    emits: [
                        'changed',
                        'items-changed',
                        'close',
                    ],
                    template: `<div class="default-modal" :data-item="item.id">
                        <button type="button" class="modal-changed" @click="$emit('changed')"></button>
                        <button type="button" class="modal-items-changed" @click="$emit('items-changed')"></button>
                        <button type="button" class="modal-close" @click="$emit('close')"></button>
                    </div>`,
                },
            },
        },
    });
}

/**
 * The details let the merchant make a template the default, see rules R5 and R12 of
 * specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('src/module/sw-experience-studio/component/sw-experience-studio-overview-default-row', () => {
    /** @behavior */
    it('offers to make a template the default, asks the merchant to confirm, and emits the change', async () => {
        const wrapper = await createWrapper({});

        expect(wrapper.get('[data-detail="default"]').text()).toBe('sw-experience-studio.overview.default.none');
        expect(wrapper.get(MAKE_DEFAULT).text()).toBe('sw-experience-studio.overview.default.makeDefault');
        expect(wrapper.get(MAKE_DEFAULT).attributes('tooltip-mock-disabled')).toBe('true');
        expect(wrapper.find(MODAL).exists()).toBe(false);

        await wrapper.get(MAKE_DEFAULT).trigger('click');

        expect(wrapper.get(MODAL).attributes('data-item')).toBe('product-detail-wide');

        await wrapper.get('.modal-changed').trigger('click');

        expect(wrapper.emitted('changed')).toHaveLength(1);
        expect(wrapper.find(MODAL).exists()).toBe(false);
        wrapper.unmount();
    });

    /** @behavior */
    it('closes the modal without a change, and gives the focus back to the button', async () => {
        const wrapper = await createWrapper({});

        await wrapper.get(MAKE_DEFAULT).trigger('click');
        await wrapper.get('.modal-close').trigger('click');

        expect(wrapper.find(MODAL).exists()).toBe(false);
        expect(wrapper.emitted('changed')).toBeUndefined();
        expect(document.activeElement).toBe(wrapper.get(MAKE_DEFAULT).element);
        wrapper.unmount();
    });

    /** @behavior */
    it('offers no change for the default of all sales channels but tells how to replace it, and offers the change for the default of a single one @spec:ES-MANAGE-009', async () => {
        const productDetail = await createWrapper({ item: item({ default: true }) });
        const productDetailB2B = await createWrapper({
            item: item({ defaultSalesChannels: [{ id: 'b2b', name: 'Madame Pinsel B2B' }] }),
        });
        const replaceHint = '.sw-experience-studio-overview-default-row__replace-hint';

        expect(productDetail.find(MAKE_DEFAULT).exists()).toBe(false);
        expect(productDetail.get(replaceHint).text()).toBe('sw-experience-studio.overview.default.replaceHint');
        expect(productDetailB2B.find(MAKE_DEFAULT).exists()).toBe(true);
        expect(productDetailB2B.find(replaceHint).exists()).toBe(false);
        productDetail.unmount();
        productDetailB2B.unmount();
    });

    /** @behavior */
    it('shows the setting as locked with the reason for a merchant without the permission', async () => {
        const wrapper = await createWrapper({ allowChange: false });
        const button = wrapper.get(MAKE_DEFAULT);

        // The button stays in the tab order, and a screen reader reads the reason with it: the tooltip shows only on
        // hover.
        expect(button.attributes('disabled')).toBeUndefined();
        expect(button.attributes('aria-disabled')).toBe('true');
        expect(button.attributes('tooltip-mock-message')).toBe(LOCKED);
        expect(button.attributes('tooltip-mock-disabled')).toBe('false');
        expect(wrapper.get(`#${button.attributes('aria-describedby')}`).text()).toBe(LOCKED);

        await button.trigger('click');

        expect(wrapper.find(MODAL).exists()).toBe(false);
        wrapper.unmount();
    });
});
