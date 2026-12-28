/**
 * @sw-package after-sales
 */
import { mount, RouterLinkStub } from '@vue/test-utils';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import type { DashboardNewsLink } from '../../helper/news-route.helper';
import fixture from '../../_fixtures/dashboard-news.fixture.json';

const [, routeItem] = fixture.items as DashboardNewsItem[];
const routeLink: DashboardNewsLink = {
    component: 'router-link',
    attributes: { to: { name: 'sw.extension.config', params: { namespace: 'SwagPayPal' } } },
    isExternal: false,
};
const urlLink: DashboardNewsLink = {
    component: 'a',
    attributes: { href: 'https://www.shopware.com/', target: '_blank', rel: 'noopener' },
    isExternal: true,
};

async function createWrapper(item: DashboardNewsItem, link = routeLink) {
    return mount(await wrapTestComponent('sw-dashboard-news-row', { sync: true }), {
        props: { item, link },
        global: {
            stubs: {
                'router-link': RouterLinkStub,
                'mt-button': {
                    template: '<button class="mt-button"><slot /></button>',
                },
                'mt-icon': {
                    props: ['name'],
                    template: '<span class="mt-icon" :data-name="name"></span>',
                },
            },
            mocks: {
                $t: (path: string, params?: { title: string }) => (params ? `${path}:${params.title}` : path),
            },
        },
    });
}

describe('src/module/sw-dashboard/component/sw-dashboard-news-row', () => {
    /** @characterization */
    it('renders the title with its date', async () => {
        const wrapper = await createWrapper(routeItem);

        expect(wrapper.find('.sw-dashboard-news-row__title').text()).toBe('Get more from PayPal');
        expect(wrapper.find('.sw-dashboard-news-row__date').text()).toBe('5 Dec');
        expect(wrapper.text()).not.toContain('Check the settings of your PayPal extension.');
    });

    /** @characterization */
    it('links the whole row to an admin page with its params', async () => {
        const wrapper = await createWrapper(routeItem);
        const link = wrapper.findComponent(RouterLinkStub);

        expect(link.classes()).toContain('sw-dashboard-news-row__link');
        expect(link.props('to')).toEqual({ name: 'sw.extension.config', params: { namespace: 'SwagPayPal' } });
        expect(link.find('.sw-dashboard-news-row__action').attributes('data-name')).toBe('regular-long-arrow-right');
        expect(link.find('.visually-hidden').exists()).toBe(false);
    });

    /** @characterization */
    it('links the whole row to a url in a new tab and says so to screen readers', async () => {
        const wrapper = await createWrapper({ ...routeItem, action: { url: 'https://www.shopware.com/' } }, urlLink);
        const link = wrapper.find('a.sw-dashboard-news-row__link');

        expect(link.attributes('href')).toBe('https://www.shopware.com/');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.attributes('rel')).toBe('noopener');
        expect(link.find('.sw-dashboard-news-row__action').attributes('data-name')).toBe('regular-external-link');
        expect(link.find('.visually-hidden').text()).toBe('sw-dashboard.news.opensInNewTab');
    });

    /** @characterization */
    it.each<[DashboardNewsItem['category'], string]>([
        ['release', 'regular-megaphone'],
        ['product', 'regular-tag'],
        ['ai', 'regular-sparkles'],
        ['event', 'solid-clock'],
        [undefined, 'regular-megaphone'],
    ])('shows the category %s in its colours and icon', async (category, icon) => {
        const wrapper = await createWrapper({ ...routeItem, category });
        const tile = wrapper.find('.sw-dashboard-news-row__category');

        expect(tile.classes()).toContain(`sw-dashboard-news-row__category--${category ?? 'none'}`);
        expect(tile.find('.mt-icon').attributes('data-name')).toBe(icon);
    });

    /** @characterization */
    it('labels the dismiss button with the title and emits dismiss', async () => {
        const wrapper = await createWrapper(routeItem);
        const button = wrapper.find('.sw-dashboard-news-row__dismiss .mt-button');

        expect(button.attributes('aria-label')).toBe('sw-dashboard.news.dismissLabel:Get more from PayPal');

        await button.trigger('click');

        expect(wrapper.emitted('dismiss')).toEqual([['paypal-checkout-tips']]);
    });

    /** @characterization */
    it('prints the title as text, not as html', async () => {
        const wrapper = await createWrapper({ ...routeItem, title: '<b>bold</b>' });

        expect(wrapper.find('.sw-dashboard-news-row__title').element.innerHTML).toBe('&lt;b&gt;bold&lt;/b&gt;');
    });
});
