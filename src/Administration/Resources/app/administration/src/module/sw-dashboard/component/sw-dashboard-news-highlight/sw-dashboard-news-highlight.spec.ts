/**
 * @sw-package after-sales
 */
import { mount, RouterLinkStub } from '@vue/test-utils';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import type { DashboardNewsLink } from '../../helper/news-route.helper';
import fixture from '../../_fixtures/dashboard-news.fixture.json';

const [urlItem] = fixture.items as DashboardNewsItem[];
const routeItem: DashboardNewsItem = {
    ...urlItem,
    action: { route: 'sw.extension.config', params: { namespace: 'SwagPayPal' } },
};

const urlLink: DashboardNewsLink = {
    component: 'a',
    attributes: { href: 'https://www.shopware.com/en/news/release-6-7-18/', target: '_blank', rel: 'noopener' },
    isExternal: true,
};
const routeLink: DashboardNewsLink = {
    component: 'router-link',
    attributes: { to: { name: 'sw.extension.config', params: { namespace: 'SwagPayPal' } } },
    isExternal: false,
};

async function createWrapper(
    item: DashboardNewsItem,
    props: { link?: DashboardNewsLink; layout?: string; isDismissed?: boolean } = {},
) {
    return mount(await wrapTestComponent('sw-dashboard-news-highlight', { sync: true }), {
        props: { item, link: urlLink, ...props },
        global: {
            stubs: {
                'router-link': RouterLinkStub,
                'sw-dashboard-news-category': true,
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

describe('src/module/sw-dashboard/component/sw-dashboard-news-highlight', () => {
    /** @characterization */
    it('renders the source line, the title and the image with the alt text from the feed', async () => {
        const wrapper = await createWrapper(urlItem);
        const image = wrapper.find('img');

        expect(wrapper.find('.sw-dashboard-news-highlight__source').text()).toBe('Shopware · 10 Dec 2026');
        expect(wrapper.find('h3').text()).toBe('Shopware 6.7.18 is out');
        expect(image.attributes('src')).toBe('https://cdn.example.com/news/release-6-7-18.png');
        expect(image.attributes('alt')).toBe('Release banner for Shopware 6.7.18');
        expect(image.attributes('loading')).toBe('lazy');
        expect(image.attributes('referrerpolicy')).toBe('no-referrer');
    });

    /** @characterization */
    it('shows only the date in the source line without a source', async () => {
        const wrapper = await createWrapper({ ...urlItem, source: undefined });

        expect(wrapper.find('.sw-dashboard-news-highlight__source').text()).toBe('10 Dec 2026');
    });

    /** @characterization */
    it('uses an empty alt text when the feed has none', async () => {
        const wrapper = await createWrapper({ ...urlItem, imageAlt: undefined });

        expect(wrapper.find('img').attributes('alt')).toBe('');
    });

    /** @characterization */
    it('shows the category in place of a missing image', async () => {
        const wrapper = await createWrapper({ ...urlItem, imageUrl: undefined });
        const category = wrapper.find('sw-dashboard-news-category-stub');

        expect(wrapper.find('img').exists()).toBe(false);
        expect(category.attributes('category')).toBe('release');
        expect(category.attributes()).toHaveProperty('banner');
    });

    /** @characterization */
    it('shows no text in the grid', async () => {
        const wrapper = await createWrapper(urlItem);

        expect(wrapper.classes()).toContain('sw-dashboard-news-highlight--card');
        expect(wrapper.find('.sw-dashboard-news-highlight__text').exists()).toBe(false);
    });

    /** @characterization */
    it.each(['wide', 'list'])('shows the text in the layout "%s"', async (layout) => {
        const wrapper = await createWrapper(urlItem, { layout });

        expect(wrapper.classes()).toContain(`sw-dashboard-news-highlight--${layout}`);
        expect(wrapper.find('.sw-dashboard-news-highlight__text').text()).toBe('See what is new in this release.');
    });

    /** @characterization */
    it('opens an external url in a new tab and says so to screen readers', async () => {
        const wrapper = await createWrapper(urlItem);
        const link = wrapper.find('a.sw-dashboard-news-highlight__action');

        expect(link.attributes('href')).toBe('https://www.shopware.com/en/news/release-6-7-18/');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.attributes('rel')).toBe('noopener');
        expect(link.text()).toContain('Read more');
        expect(link.find('.mt-icon').attributes('data-name')).toBe('regular-external-link-s');
        expect(link.find('.visually-hidden').text()).toBe('sw-dashboard.news.opensInNewTab');
    });

    /** @characterization */
    it('falls back to a default label without a cta label', async () => {
        const wrapper = await createWrapper({ ...routeItem, ctaLabel: undefined }, { link: routeLink });

        expect(wrapper.find('.sw-dashboard-news-highlight__action').text()).toBe('sw-dashboard.news.defaultCtaLabel');
    });

    /** @characterization */
    it('links an admin page with its params', async () => {
        const wrapper = await createWrapper(routeItem, { link: routeLink });
        const link = wrapper.findComponent(RouterLinkStub);

        expect(link.classes()).toContain('sw-dashboard-news-highlight__action');
        expect(link.props('to')).toEqual({ name: 'sw.extension.config', params: { namespace: 'SwagPayPal' } });
        expect(link.find('.mt-icon').attributes('data-name')).toBe('regular-long-arrow-right');
        expect(link.find('.visually-hidden').exists()).toBe(false);
    });

    /** @characterization */
    it('labels the dismiss button with the title and emits dismiss', async () => {
        const wrapper = await createWrapper(urlItem);
        const button = wrapper.find('.sw-dashboard-news-highlight__dismiss .mt-button');

        expect(button.attributes('aria-label')).toBe('sw-dashboard.news.dismissLabel:Shopware 6.7.18 is out');

        await button.trigger('click');

        expect(wrapper.emitted('dismiss')).toEqual([['release-6-7-18']]);
    });

    /** @characterization */
    it('restores a dismissed item with the same button', async () => {
        const wrapper = await createWrapper(urlItem, { isDismissed: true });
        const button = wrapper.find('.sw-dashboard-news-highlight__dismiss .mt-button');

        expect(button.attributes('aria-label')).toBe('sw-dashboard.news.restoreLabel:Shopware 6.7.18 is out');

        await button.trigger('click');

        expect(wrapper.emitted('restore')).toEqual([['release-6-7-18']]);
        expect(wrapper.emitted('dismiss')).toBeUndefined();
    });

    /** @characterization */
    it('prints text as text, not as html', async () => {
        const wrapper = await createWrapper({ ...urlItem, title: '<b>bold</b>' });

        expect(wrapper.find('h3').element.innerHTML).toBe('&lt;b&gt;bold&lt;/b&gt;');
    });
});
