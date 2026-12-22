/**
 * @sw-package discovery
 */
import { shallowMount } from '@vue/test-utils';
import type { LayoutOverviewFilterPill } from './index';

async function createWrapper(pills: LayoutOverviewFilterPill[]) {
    return shallowMount(await wrapTestComponent('sw-experience-studio-overview-filter-pills', { sync: true }), {
        props: { pills },
        global: {
            stubs: {
                'mt-badge': {
                    props: [
                        'variant',
                        'size',
                    ],
                    template: '<span class="mt-badge-stub" :data-variant="variant" :data-size="size"><slot /></span>',
                },
            },
        },
    });
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-filter-pills', () => {
    /** @characterization */
    it('shows one pill for each entry with its label and a remove button', async () => {
        const wrapper = await createWrapper([
            { key: 'kinds-product', label: 'Product page' },
            { key: 'recent', label: 'Edited recently' },
        ]);
        const pills = wrapper.findAll('.sw-experience-studio-overview-filter-pills__pill');

        expect(pills.map((pill) => pill.attributes('data-pill'))).toEqual([
            'kinds-product',
            'recent',
        ]);
        expect(pills.map((pill) => pill.text())).toEqual([
            'Product page',
            'Edited recently',
        ]);
        expect(pills[0].get('button').attributes('aria-label')).toBe('sw-experience-studio.overview.filter.remove');
    });

    /**
     * A neutral badge of Meteor, because a filter is no status.
     * @characterization
     */
    it('shows each pill as a neutral badge of Meteor', async () => {
        const wrapper = await createWrapper([{ key: 'recent', label: 'Edited recently' }]);
        const pill = wrapper.get('[data-pill="recent"]');

        expect(pill.classes()).toContain('mt-badge-stub');
        expect(pill.attributes()).toEqual(expect.objectContaining({ 'data-variant': 'neutral', 'data-size': 'm' }));
    });

    /** @characterization */
    it('shows no pill without an entry', async () => {
        const wrapper = await createWrapper([]);

        expect(wrapper.find('.sw-experience-studio-overview-filter-pills__pill').exists()).toBe(false);
    });

    /** @characterization */
    it('emits the key of the pill whose remove button is clicked', async () => {
        const wrapper = await createWrapper([
            { key: 'kinds-product', label: 'Product page' },
            { key: 'recent', label: 'Edited recently' },
        ]);

        await wrapper.get('[data-pill="recent"] .sw-experience-studio-overview-filter-pills__remove').trigger('click');

        expect(wrapper.emitted('remove')).toEqual([['recent']]);
    });
});
