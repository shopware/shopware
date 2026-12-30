/**
 * @sw-package after-sales
 */
import { mount } from '@vue/test-utils';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';

async function createWrapper(props: { category?: DashboardNewsItem['category']; banner?: boolean }) {
    return mount(await wrapTestComponent('sw-dashboard-news-category', { sync: true }), {
        props,
        global: {
            stubs: {
                'mt-icon': {
                    props: ['name'],
                    template: '<span class="mt-icon" :data-name="name"></span>',
                },
            },
        },
    });
}

describe('src/module/sw-dashboard/component/sw-dashboard-news-category', () => {
    /** @characterization */
    it.each<[DashboardNewsItem['category'], string]>([
        ['release', 'regular-megaphone'],
        ['product', 'regular-tag'],
        ['ai', 'regular-sparkles'],
        ['event', 'solid-clock'],
        [undefined, 'regular-megaphone'],
    ])('shows the category %s in its colours and icon', async (category, icon) => {
        const wrapper = await createWrapper({ category });

        expect(wrapper.classes()).toContain(`sw-dashboard-news-category--${category ?? 'none'}`);
        expect(wrapper.classes()).not.toContain('sw-dashboard-news-category--banner');
        expect(wrapper.find('.mt-icon').attributes('data-name')).toBe(icon);
    });

    /** @characterization */
    it('fills the place of an image as a banner', async () => {
        const wrapper = await createWrapper({ category: 'ai', banner: true });

        expect(wrapper.classes()).toContain('sw-dashboard-news-category--banner');
    });
});
