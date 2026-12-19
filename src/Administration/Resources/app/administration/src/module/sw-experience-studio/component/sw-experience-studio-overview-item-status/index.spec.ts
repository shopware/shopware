/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

async function createWrapper(status: string) {
    return mount(await wrapTestComponent('sw-experience-studio-overview-item-status', { sync: true }), {
        props: { status },
        global: {
            stubs: {
                'mt-status-dot': {
                    props: [
                        'variant',
                        'size',
                    ],
                    template: '<span class="status-dot-stub" :data-variant="variant" :data-size="size"></span>',
                },
            },
        },
    });
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-item-status', () => {
    /**
     * An item with changes that are not published yet gets the colour of attention.
     * @characterization
     */
    it.each([
        {
            status: 'published',
            variant: 'positive',
            label: 'sw-experience-studio.overview.status.published',
        },
        {
            status: 'unpublished_changes',
            variant: 'attention',
            label: 'sw-experience-studio.overview.status.unpublishedChanges',
        },
    ])('shows the dot in its colour and the name of the status $status', async ({ status, variant, label }) => {
        const wrapper = await createWrapper(status);
        const dot = wrapper.get('.status-dot-stub');

        expect(wrapper.text()).toBe(label);
        expect(dot.attributes('data-variant')).toBe(variant);
        expect(dot.attributes('data-size')).toBe('s');
    });
});
