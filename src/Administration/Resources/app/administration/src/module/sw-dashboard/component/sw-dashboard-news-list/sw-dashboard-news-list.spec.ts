/**
 * @sw-package after-sales
 */
import { mount } from '@vue/test-utils';
import type { DashboardNewsLink } from '../../helper/news-route.helper';
import { highlight, row } from '../../_fixtures/dashboard-news.fixtures';

const link: DashboardNewsLink = {
    component: 'a',
    attributes: { href: 'https://www.shopware.com/', target: '_blank', rel: 'noopener' },
    isExternal: true,
};

async function createWrapper(props = {}) {
    const items = [
        highlight('n1'),
        row('n2'),
    ];

    return mount(await wrapTestComponent('sw-dashboard-news-list', { sync: true }), {
        props: { items, links: new Map(items.map(({ id }) => [id, link])), ...props },
        global: {
            stubs: {
                'sw-dashboard-news-row': {
                    props: ['item', 'link'],
                    template:
                        '<button class="row" :data-link="link.component" @click="$emit(\'dismiss\', item.id)">{{ item.id }}</button>',
                },
                'sw-dashboard-news-highlight': {
                    props: [
                        'item',
                        'link',
                        'layout',
                        'isDismissed',
                    ],
                    template:
                        '<button :class="layout" :data-link="link.component" @click="$emit(isDismissed ? \'restore\' : \'dismiss\', item.id)">{{ item.id }}</button>',
                },
            },
        },
    });
}

describe('src/module/sw-dashboard/component/sw-dashboard-news-list', () => {
    /** @characterization */
    it.each([
        ['large items', '.list', {}],
        ['lines when it is compact', '.row', { compact: true }],
    ])('shows all items with their link as %s', async (_name, selector, props) => {
        const wrapper = await createWrapper(props);
        const items = wrapper.findAll(`li > ${selector}`);

        expect(items.map((item) => item.text())).toEqual(['n1', 'n2']);
        expect(items.map((item) => item.attributes('data-link'))).toEqual(['a', 'a']);
    });

    /** @characterization */
    it.each([
        ['dismiss', 'a large item', {}],
        ['dismiss', 'a line', { compact: true }],
        ['restore', 'a dismissed item', { isDismissed: true }],
    ])('passes on "%s" of %s', async (event, _name, props) => {
        const wrapper = await createWrapper(props);

        await wrapper.find('button').trigger('click');

        expect(wrapper.emitted(event)).toEqual([['n1']]);
    });
});
