/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

const productDetailWide: ContentSystemLayoutOverviewItem = {
    id: 'wide',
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
};

const css = (element: string) => `.sw-experience-studio-overview-assignment-row__${element}`;

async function createWrapper(allowEdit: boolean) {
    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-assignment-row', { sync: true }), {
        props: { item: productDetailWide, label: '68 products', allowEdit },
        attachTo: document.body,
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                'mt-icon': true,
                // Hands an icon the size that Meteor gives it in a button of this size.
                'mt-button': { template: '<button type="button"><slot name="iconFront" :size="8" /><slot /></button>' },
                // The flyout names its template and the row it opens at, and its buttons emit what it can emit.
                'sw-experience-studio-overview-assignment-flyout': {
                    props: [
                        'item',
                        'anchorElement',
                    ],
                    emits: [
                        'saved',
                        'items-changed',
                        'close',
                    ],
                    template: `<div class="flyout" :data-item="item.id" :data-anchor="anchorElement.className">
                        <button type="button" class="flyout-saved" @click="$emit('saved', item.id)"></button>
                        <button type="button" class="flyout-items-changed" @click="$emit('items-changed')"></button>
                        <button type="button" class="flyout-close" @click="$emit('close')"></button>
                    </div>`,
                },
            },
        },
    });

    return {
        wrapper,
        edit: () => wrapper.find(css('edit')),
        flyout: () => wrapper.find('.flyout'),
        click: async (selector: string): Promise<void> => {
            await wrapper.get(selector).trigger('click');
            await flushPromises();
        },
    };
}

/**
 * The row in the details of a template that tells how many products or categories are assigned to it, and opens the
 * change of the assignments, see rules R6, R8 and R12 of specs/content/experience-studio/layout-management.md.
 */
describe('src/module/sw-experience-studio/component/sw-experience-studio-overview-assignment-row', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells a merchant who may not edit only the number', async () => {
        const view = await createWrapper(false);

        expect(view.wrapper.get('dd').text()).toBe('68 products');
        expect(view.wrapper.find('button').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('keeps the number a text, with the button Assignments and a small pencil next to it', async () => {
        const view = await createWrapper(true);

        expect(view.wrapper.get(css('label')).text()).toBe('68 products');
        expect(view.wrapper.get(css('label')).element.tagName).toBe('SPAN');
        expect(view.edit().text()).toBe('sw-experience-studio.overview.assignment.edit');
        expect(view.edit().get('mt-icon-stub').attributes()).toEqual(
            expect.objectContaining({ name: 'regular-pencil-s', size: '8px' }),
        );
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('opens the assignment of the template below the row, and closes it on a second click', async () => {
        const view = await createWrapper(true);

        expect(view.edit().attributes('aria-haspopup')).toBe('dialog');
        expect(view.edit().attributes('aria-expanded')).toBe('false');
        expect(view.flyout().exists()).toBe(false);

        await view.click(css('edit'));

        expect(view.flyout().attributes('data-item')).toBe('wide');
        expect(view.flyout().attributes('data-anchor')).toBe('sw-experience-studio-overview-assignment-row');
        expect(view.edit().attributes('aria-expanded')).toBe('true');

        await view.click(css('edit'));

        expect(view.flyout().exists()).toBe(false);
        expect(view.edit().attributes('aria-expanded')).toBe('false');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('closes the assignment on cancel, changes nothing and gives the focus back to the button', async () => {
        const view = await createWrapper(true);
        await view.click(css('edit'));

        await view.click('.flyout-close');

        expect(view.flyout().exists()).toBe(false);
        expect(view.wrapper.emitted('changed')).toBeUndefined();
        expect(document.activeElement).toBe(view.edit().element);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        ['saved the assignments', '.flyout-saved'],
        ['found that a different user deleted the template', '.flyout-items-changed'],
    ])('closes and lets the Overview show the current numbers once the assignment %s', async (_case, button) => {
        const view = await createWrapper(true);
        await view.click(css('edit'));

        await view.click(button);

        expect(view.flyout().exists()).toBe(false);
        expect(view.wrapper.emitted('changed')).toHaveLength(1);
        expect(document.activeElement).toBe(view.edit().element);
    });
});
