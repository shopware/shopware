/**
 * @sw-package after-sales
 */
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import fixture from '../../_fixtures/dashboard-news.fixture.json';

const [urlItem] = fixture.items as DashboardNewsItem[];
const routeItem: DashboardNewsItem = {
    ...urlItem,
    action: { route: 'sw.extension.config', params: { namespace: 'SwagPayPal' } },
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
    return mount(await wrapTestComponent('sw-dashboard-news-highlight', { sync: true }), {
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

describe('src/module/sw-dashboard/component/sw-dashboard-news-highlight', () => {
    /** @characterization */
    it('renders title, text and image with the alt text from the feed', async () => {
        const wrapper = await createWrapper(urlItem);

        expect(wrapper.find('h3').text()).toBe('Shopware 6.7.18 is out');
        expect(wrapper.text()).toContain('See what is new in this release.');
        expect(wrapper.find('img').attributes('src')).toBe('https://cdn.example.com/news/release-6-7-18.png');
        expect(wrapper.find('img').attributes('alt')).toBe('Release banner for Shopware 6.7.18');
    });

    /** @characterization */
    it('uses an empty alt text when the feed has none', async () => {
        const wrapper = await createWrapper({ ...urlItem, imageAlt: undefined });

        expect(wrapper.find('img').attributes('alt')).toBe('');
    });

    /** @characterization */
    it('renders no image without an image url', async () => {
        const wrapper = await createWrapper({ ...urlItem, imageUrl: undefined });

        expect(wrapper.find('img').exists()).toBe(false);
    });

    /** @characterization */
    it('opens an external url in a new tab', async () => {
        const wrapper = await createWrapper(urlItem);
        const link = wrapper.find('a.mt-link');

        expect(link.attributes('href')).toBe('https://www.shopware.com/en/news/release-6-7-18/');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.text()).toBe('Read more');
    });

    /** @characterization */
    it('falls back to a default label without a cta label', async () => {
        const wrapper = await createWrapper({ ...urlItem, ctaLabel: undefined });

        expect(wrapper.find('a.mt-link').text()).toBe('sw-dashboard.news.defaultCtaLabel');
    });

    /** @characterization */
    it('opens an admin page with its params', async () => {
        const push = jest.spyOn(router, 'push').mockResolvedValue(undefined);
        const wrapper = await createWrapper(routeItem);

        await wrapper.find('.sw-dashboard-news-highlight__body .mt-button').trigger('click');

        expect(push).toHaveBeenCalledWith({ name: 'sw.extension.config', params: { namespace: 'SwagPayPal' } });
    });

    /** @characterization */
    it('renders the item without an action when the admin page cannot be opened', async () => {
        const wrapper = await createWrapper({ ...routeItem, action: { route: 'sw.extension.config' } });

        expect(wrapper.find('h3').text()).toBe('Shopware 6.7.18 is out');
        expect(wrapper.find('.sw-dashboard-news-highlight__body .mt-button').exists()).toBe(false);
        expect(wrapper.find('a.mt-link').exists()).toBe(false);
    });

    /** @characterization */
    it('renders the item without an action when the user may not open the admin page', async () => {
        const wrapper = await createWrapper(routeItem, () => false);

        expect(wrapper.find('h3').text()).toBe('Shopware 6.7.18 is out');
        expect(wrapper.find('.sw-dashboard-news-highlight__body .mt-button').exists()).toBe(false);
    });

    /** @characterization */
    it('labels the dismiss button with the title and emits dismiss', async () => {
        const wrapper = await createWrapper(urlItem);
        const button = wrapper.find('.sw-dashboard-news-highlight__dismiss');

        expect(button.attributes('aria-label')).toBe('sw-dashboard.news.dismissLabel:Shopware 6.7.18 is out');

        await button.trigger('click');

        expect(wrapper.emitted('dismiss')).toEqual([['release-6-7-18']]);
    });

    /** @characterization */
    it('prints text as text, not as html', async () => {
        const wrapper = await createWrapper({ ...urlItem, title: '<b>bold</b>' });

        expect(wrapper.find('h3').element.innerHTML).toBe('&lt;b&gt;bold&lt;/b&gt;');
    });
});
