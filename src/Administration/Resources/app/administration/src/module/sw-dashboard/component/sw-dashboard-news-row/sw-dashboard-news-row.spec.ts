/**
 * @sw-package after-sales
 */
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import fixture from '../../_fixtures/dashboard-news.fixture.json';

const [, routeItem] = fixture.items as DashboardNewsItem[];
const urlItem: DashboardNewsItem = {
    ...routeItem,
    ctaLabel: undefined,
    action: { url: 'https://www.shopware.com/' },
};

const router = createRouter({
    history: createMemoryHistory(),
    routes: [
        {
            name: 'sw.extension.config',
            path: '/config/:namespace',
            component: {},
            meta: { privilege: 'system.plugin_maintain' },
        },
    ],
});

async function createWrapper(item: DashboardNewsItem, can = () => true) {
    return mount(await wrapTestComponent('sw-dashboard-news-row', { sync: true }), {
        props: { item },
        global: {
            stubs: {
                'mt-link': {
                    props: ['to', 'type', 'target'],
                    template: '<a class="mt-link" :href="to" :target="target"><slot /></a>',
                },
                'mt-button': {
                    template: '<button class="mt-button"><slot /></button>',
                },
                'mt-icon': true,
            },
            mocks: {
                $t: (path: string, params?: { title: string }) => (params ? `${path}:${params.title}` : path),
                $router: router,
            },
            provide: { acl: { can } },
        },
    });
}

describe('src/module/sw-dashboard/component/sw-dashboard-news-row', () => {
    /** @characterization */
    it('renders title and text', async () => {
        const wrapper = await createWrapper(routeItem);

        expect(wrapper.find('h3').text()).toBe('Get more from PayPal');
        expect(wrapper.text()).toContain('Check the settings of your PayPal extension.');
    });

    /** @characterization */
    it('opens an admin page with its params', async () => {
        const push = jest.spyOn(router, 'push').mockResolvedValue(undefined);
        const wrapper = await createWrapper(routeItem);
        const button = wrapper.find('.sw-dashboard-news-row__body + .mt-button');

        expect(button.text()).toBe('Open the settings');

        await button.trigger('click');

        expect(push).toHaveBeenCalledWith({ name: 'sw.extension.config', params: { namespace: 'SwagPayPal' } });
    });

    /** @characterization */
    it('renders the item without an action when the admin page cannot be opened', async () => {
        const wrapper = await createWrapper({ ...routeItem, action: { route: 'sw.extension.config' } });

        expect(wrapper.find('h3').text()).toBe('Get more from PayPal');
        expect(wrapper.findAll('.mt-button')).toHaveLength(1);
        expect(wrapper.find('a.mt-link').exists()).toBe(false);
    });

    /** @characterization */
    it('renders the item without an action when the user may not open the admin page', async () => {
        const wrapper = await createWrapper(routeItem, () => false);

        expect(wrapper.find('h3').text()).toBe('Get more from PayPal');
        expect(wrapper.findAll('.mt-button')).toHaveLength(1);
    });

    /** @characterization */
    it('opens an external url in a new tab with the default label', async () => {
        const wrapper = await createWrapper(urlItem);
        const link = wrapper.find('a.mt-link');

        expect(link.attributes('href')).toBe('https://www.shopware.com/');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.text()).toBe('sw-dashboard.news.defaultCtaLabel');
    });

    /** @characterization */
    it('labels the dismiss button with the title and emits dismiss', async () => {
        const wrapper = await createWrapper(routeItem);
        const button = wrapper.find('.sw-dashboard-news-row__dismiss');

        expect(button.attributes('aria-label')).toBe('sw-dashboard.news.dismissLabel:Get more from PayPal');

        await button.trigger('click');

        expect(wrapper.emitted('dismiss')).toEqual([['paypal-checkout-tips']]);
    });
});
