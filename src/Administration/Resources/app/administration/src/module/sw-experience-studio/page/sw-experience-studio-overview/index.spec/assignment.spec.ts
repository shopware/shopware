import type { LocationQuery } from 'vue-router';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import { mountOverview, overviewItem, translateWithValues } from './overview-page.fixtures';

const productDetailWide = overviewItem({ name: 'Product Detail Wide', kind: 'product', usage: 1, assignedCount: 1 });
const productDetailOld = overviewItem({ name: 'Product Detail Old', kind: 'product', usage: 1, assignedCount: 1 });
const blackWeek = overviewItem({ name: 'Black Week', unused: true });

// The roles of the Experience Studio grant the read privilege of products; the mock of the ACL does not expand roles.
const EDITOR = [
    'experience_studio.viewer',
    'experience_studio.editor',
    'product:read',
];

const ASSIGNED = '[data-detail="assigned"]';
const FLYOUT = '.assignment-flyout';
const EDIT = '.sw-experience-studio-overview-assignment-row__edit';

/** Mounts the Overview, whose details show the assignments of the selected template. */
async function mountWithAssignments(
    query: LocationQuery,
    privileges: string[] = EDITOR,
    items: ContentSystemLayoutOverviewItem[] = [
        productDetailWide,
        productDetailOld,
        blackWeek,
    ],
) {
    const view = await mountOverview({
        items,
        query,
        privileges,
        translate: translateWithValues,
        stubs: {
            // The flyout names its template, and its buttons emit what it can emit.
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
                template: `<div class="assignment-flyout" :data-item="item.id">
                    <button type="button" class="flyout-saved" @click="$emit('saved', item.id)"></button>
                    <button type="button" class="flyout-items-changed" @click="$emit('items-changed')"></button>
                    <button type="button" class="flyout-close" @click="$emit('close')"></button>
                </div>`,
            },
        },
    });

    return {
        ...view,
        edit: () => view.wrapper.find(`.sw-experience-studio-overview-details ${EDIT}`),
        flyout: () => view.wrapper.find(FLYOUT),
    };
}

/**
 * The merchant opens the assignment of a template from its details, see rule R6 of
 * specs/content/experience-studio/layout-management.md.
 */
describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (assignment)', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers the change of the assignments in the details only to a merchant who may edit', async () => {
        const viewer = await mountWithAssignments({ selected: 'product-detail-wide' }, ['experience_studio.viewer']);

        expect(viewer.wrapper.get(ASSIGNED).text()).toBe('sw-experience-studio.overview.assigned.product {"count":1}');
        expect(viewer.edit().exists()).toBe(false);
        viewer.wrapper.unmount();
        jest.restoreAllMocks();

        const editor = await mountWithAssignments({ selected: 'product-detail-wide' });

        expect(editor.wrapper.get(ASSIGNED).text()).toBe('sw-experience-studio.overview.assigned.product {"count":1}');

        await editor.click(`.sw-experience-studio-overview-details ${EDIT}`);

        expect(editor.flyout().attributes('data-item')).toBe('product-detail-wide');
    });

    /**
     * The details half of the example: the Overview shows the usage that the server answers, and the details do not
     * offer the assignments, which list the products. The specs of the server test the usage for this user.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        ['the permission to view layouts', ['experience_studio.viewer']],
        [
            'the permission to edit layouts',
            [
                'experience_studio.viewer',
                'experience_studio.editor',
            ],
        ],
    ])(
        'shows the usage of a template but not its products to a user with %s who cannot read products @spec:ES-OVERVIEW-048',
        async (_case, privileges) => {
            const wide = { ...productDetailWide, usage: 68, assignedCount: 68 };
            const view = await mountWithAssignments({ view: 'product', selected: wide.id }, privileges, [
                wide,
                productDetailOld,
            ]);
            const usage = '{"count":68}';
            const row = view.wrapper.get(`[data-item-id="${wide.id}"]`).element.closest('tr');

            expect(row?.querySelector('[data-column="usage"]')?.textContent?.trim()).toBe(
                `sw-experience-studio.overview.usage.product ${usage}`,
            );
            expect(view.wrapper.get('[data-detail="usage"]').text()).toBe(
                `sw-experience-studio.overview.usage.product ${usage}`,
            );
            expect(view.wrapper.get(ASSIGNED).text()).toBe(`sw-experience-studio.overview.assigned.product ${usage}`);
            expect(view.edit().exists()).toBe(false);
            expect(view.flyout().exists()).toBe(false);
        },
    );

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the new numbers of the templates after a save', async () => {
        const view = await mountWithAssignments({ selected: 'product-detail-wide' });
        await view.click(`.sw-experience-studio-overview-details ${EDIT}`);
        expect(view.flyout().exists()).toBe(true);

        view.server.items = [
            { ...productDetailWide, usage: 2, assignedCount: 2 },
            { ...productDetailOld, usage: 0, assignedCount: 0, unused: true },
            blackWeek,
        ];
        await view.click('.flyout-saved');

        expect(view.overviewService.getOverview).toHaveBeenCalledTimes(2);
        expect(view.flyout().exists()).toBe(false);
        expect(view.wrapper.get(ASSIGNED).text()).toBe('sw-experience-studio.overview.assigned.product {"count":2}');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the current list when a different user deleted the template', async () => {
        const view = await mountWithAssignments({ selected: 'product-detail-wide' });
        await view.click(`.sw-experience-studio-overview-details ${EDIT}`);
        expect(view.flyout().exists()).toBe(true);

        view.server.items = [
            productDetailOld,
            blackWeek,
        ];
        await view.click('.flyout-items-changed');

        expect(view.overviewService.getOverview).toHaveBeenCalledTimes(2);
        expect(view.flyout().exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-overview-details').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('closes the flyout when the details show a different item', async () => {
        const view = await mountWithAssignments({ selected: 'product-detail-wide' });
        await view.click(`.sw-experience-studio-overview-details ${EDIT}`);
        expect(view.flyout().exists()).toBe(true);

        view.route.query = { selected: 'product-detail-old' };
        await flushPromises();

        expect(view.flyout().exists()).toBe(false);
        expect(view.edit().attributes('aria-expanded')).toBe('false');

        view.route.query = { selected: 'product-detail-wide' };
        await flushPromises();

        expect(view.flyout().exists()).toBe(false);
    });
});
