import type { LocationQuery } from 'vue-router';
import 'src/module/sw-experience-studio/store/experience-studio-workspace.store';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import { mountOverview, overviewItem } from './overview-page.fixtures';

function workspace(id: string, name: string): ContentSystemLayoutOverviewWorkspace {
    return { id, name, itemCount: 0, createdAt: '2026-11-20T09:00:00.000+00:00', createdBy: null };
}

const LEGAL_ID = 'a'.repeat(32);
const SPRING_ID = 'b'.repeat(32);
const SERVICE_ID = 'c'.repeat(32);

const spring = workspace(SPRING_ID, 'Spring collection 2027');
const wallpaper = workspace('d'.repeat(32), 'Wallpaper collab launch');
const servicePages = workspace(SERVICE_ID, 'Service pages');

const legal: ContentSystemLayoutLabel = { id: LEGAL_ID, name: 'Legal', color: 'teal', itemCount: 0 };

const colourFamily = overviewItem({ name: 'Colour family' });
const inspiration = overviewItem({ name: 'Inspiration' });
const productDetail = overviewItem({ name: 'Product Detail', kind: 'product', usage: 3 });

/** Mounts the Overview with the bulk bar and the label menu, and adds the actions and queries of the selection. */
async function mountWithSelection(query: LocationQuery = {}, privileges?: string[]) {
    jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
    const addLayouts = jest.spyOn(Shopware.Store.get('experienceStudioWorkspace'), 'addLayouts');
    const view = await mountOverview({
        items: [
            colourFamily,
            inspiration,
            productDetail,
        ],
        workspaces: [
            spring,
            wallpaper,
        ],
        labels: [legal],
        query,
        privileges,
        parts: [
            'sw-experience-studio-overview-bulk-bar',
            'sw-experience-studio-overview-label-menu',
            'sw-experience-studio-overview-label-chip',
        ],
        stubs: {
            // Emits the new workspace.
            'sw-experience-studio-overview-workspace-modal': {
                props: ['layoutIds'],
                emits: ['created'],
                template: `<button class="workspace-modal-stub" @click="$emit('created', '${SERVICE_ID}')"></button>`,
            },
        },
    });
    const setChecked = async (selector: string, checked: boolean): Promise<void> => {
        await view.wrapper.get<HTMLInputElement>(`${selector} input`).setValue(checked);
        await flushPromises();
    };

    return {
        ...view,
        addLayouts,
        check: (itemId: string, checked = true) => setChecked(`[data-check-item="${itemId}"]`, checked),
        checkAll: (checked: boolean) => setChecked('.sw-experience-studio-overview-table__check-all', checked),
        checkedNames: () =>
            view.wrapper
                .findAll(`.sw-experience-studio-overview-table__row.is--checked .sw-experience-studio-overview-table__name`)
                .map((name) => name.text()),
        bulkCount: () => view.wrapper.find('.sw-experience-studio-overview-bulk-bar__count'),
        selectAllState: () => {
            const input = view.wrapper.get<HTMLInputElement>(
                `.sw-experience-studio-overview-table__check-all input`,
            ).element;

            return input.indeterminate ? 'some' : String(input.checked);
        },
        labelsOf: (itemId: string) =>
            view.wrapper
                .get(`[data-item-id="${itemId}"]`)
                .element.closest('tr')!
                .querySelectorAll('[data-column="labels"] .sw-experience-studio-overview-label-chip').length,
    };
}

/**
 * The merchant selects items in the table of the Overview and changes them in one action, see rule R15 of
 * specs/content/experience-studio/layout-management.md and rules R5 and R6 of
 * specs/content/experience-studio/layout-workspaces.md.
 */
describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (selection)', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers no selection to a user who cannot change items', async () => {
        const view = await mountWithSelection({}, ['experience_studio.viewer']);

        expect(view.wrapper.find('.sw-experience-studio-overview-table__check').exists()).toBe(false);
        expect(view.listedNames()).toEqual([
            'Colour family',
            'Inspiration',
            'Product Detail',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the actions for the selected items over the head of the table, which keeps the column names', async () => {
        const view = await mountWithSelection();
        const sortTabindexes = () =>
            view.wrapper.findAll('thead [data-column]').map((button) => button.attributes('tabindex'));

        expect(view.bulkCount().exists()).toBe(false);

        await view.check('colour-family');
        await view.check('inspiration');

        expect(view.checkedNames()).toEqual([
            'Colour family',
            'Inspiration',
        ]);
        expect(view.bulkCount().text()).toBe('sw-experience-studio.overview.bulk.count');
        expect(view.wrapper.get('[role="toolbar"]').element.closest('table')).toBeNull();
        expect(view.wrapper.find('thead th[data-column-head]').exists()).toBe(true);
        expect(sortTabindexes().every((tabindex) => tabindex === '-1')).toBe(true);

        await view.click('.sw-experience-studio-overview-bulk-bar__deselect');

        expect(view.checkedNames()).toEqual([]);
        expect(view.bulkCount().exists()).toBe(false);
        expect(sortTabindexes()).not.toContain('-1');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('selects all listed items, or none when all of them are selected already', async () => {
        const view = await mountWithSelection();

        expect(view.selectAllState()).toBe('false');

        await view.check('inspiration');

        expect(view.selectAllState()).toBe('some');

        await view.checkAll(true);

        expect(view.selectAllState()).toBe('true');
        expect(view.checkedNames()).toEqual([
            'Colour family',
            'Inspiration',
            'Product Detail',
        ]);

        await view.checkAll(false);

        expect(view.checkedNames()).toEqual([]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers to label the selected items, to add them to a workspace or to clear the selection, until the view changes @spec:ES-MANAGE-020', async () => {
        const view = await mountWithSelection();

        await view.check('colour-family');
        await view.check('product-detail');

        const bar = view.wrapper.get('.sw-experience-studio-overview-bulk-bar');
        const action = (name: string) => bar.find(`.sw-experience-studio-overview-bulk-bar__${name}`);

        // The bar of the bulk actions tells the number, see its own spec.
        expect(view.checkedNames()).toEqual(['Colour family', 'Product Detail']);
        expect(view.bulkCount().exists()).toBe(true);
        expect(action('label').exists()).toBe(true);
        expect(action('add-to-workspace').exists()).toBe(true);
        expect(action('deselect').exists()).toBe(true);
        expect(bar.find('[class*="delete"]').exists()).toBe(false);
        expect(bar.find('[class*="publish"]').exists()).toBe(false);

        view.route.query = { view: 'landing_page' };
        await flushPromises();

        expect(view.checkedNames()).toEqual([]);
        expect(view.bulkCount().exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('clears the selection when the merchant opens a different view', async () => {
        const view = await mountWithSelection();

        await view.check('colour-family');
        view.route.query = { view: 'landing_page' };
        await flushPromises();

        expect(view.checkedNames()).toEqual([]);
        expect(view.bulkCount().exists()).toBe(false);

        await view.check('inspiration');
        view.route.query = { label: LEGAL_ID };
        await flushPromises();

        expect(view.bulkCount().exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('keeps the selection while the search hides a selected item, until the view changes', async () => {
        const view = await mountWithSelection();

        await view.check('colour-family');
        await view.check('product-detail');
        view.route.query = { search: 'Colour' };
        await flushPromises();

        expect(view.checkedNames()).toEqual(['Colour family']);
        expect(view.bulkCount().exists()).toBe(true);

        view.route.query = {};
        await flushPromises();

        expect(view.checkedNames()).toEqual([
            'Colour family',
            'Product Detail',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-018 adds a label to the two selected items', async () => {
        const view = await mountWithSelection();
        view.labelService.assign.mockImplementationOnce(() => {
            view.server.labels = [{ ...legal, itemCount: 2 }];

            return Promise.resolve({
                label: { id: LEGAL_ID, name: 'Legal', color: 'teal' },
                created: false,
                assigned: 2,
                notAssigned: 0,
                notAssignedLayoutIds: [],
            });
        });

        await view.check('colour-family');
        await view.check('inspiration');
        await view.click(`.sw-experience-studio-overview-label-menu__label[data-label="${LEGAL_ID}"]`);

        expect(view.labelService.assign).toHaveBeenCalledWith({
            layoutIds: [
                'colour-family',
                'inspiration',
            ],
            labelId: LEGAL_ID,
        });
        expect(view.labelsOf('colour-family')).toBe(1);
        expect(view.labelsOf('inspiration')).toBe(1);
        expect(view.labelsOf('product-detail')).toBe(0);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('ticks the label that the selected items got, also for a selected item that the search hides', async () => {
        const view = await mountWithSelection();
        view.labelService.assign.mockResolvedValueOnce({
            label: { id: LEGAL_ID, name: 'Legal', color: 'teal' },
            created: false,
            assigned: 2,
            notAssigned: 0,
            notAssignedLayoutIds: [],
        });
        const legalInMenu = () =>
            view.wrapper.get(`.sw-experience-studio-overview-label-menu__label[data-label="${LEGAL_ID}"]`);

        await view.check('colour-family');
        await view.check('product-detail');
        view.route.query = { search: 'Colour' };
        await flushPromises();

        expect(legalInMenu().attributes('aria-checked')).toBe('false');

        await legalInMenu().trigger('click');
        await flushPromises();

        expect(view.labelService.assign).toHaveBeenCalledWith({
            layoutIds: [
                'colour-family',
                'product-detail',
            ],
            labelId: LEGAL_ID,
        });
        expect(legalInMenu().attributes('aria-checked')).toBe('true');
        expect(view.labelsOf('colour-family')).toBe(1);
    });

    /**
     * An item that a different user deleted stayed selected, and each following action failed for it again.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('removes a selected item that does not exist any more from the selection', async () => {
        const view = await mountWithSelection();
        view.labelService.assign.mockImplementationOnce(() => {
            view.server.items = [
                { ...colourFamily, labelIds: [LEGAL_ID] },
                productDetail,
            ];

            return Promise.resolve({
                label: { id: LEGAL_ID, name: 'Legal', color: 'teal' },
                created: false,
                assigned: 1,
                notAssigned: 1,
                notAssignedLayoutIds: ['inspiration'],
            });
        });
        view.labelService.unassign.mockResolvedValueOnce({ unassigned: 1, notUnassigned: 0, notUnassignedLayoutIds: [] });
        const legalInMenu = `.sw-experience-studio-overview-label-menu__label[data-label="${LEGAL_ID}"]`;

        await view.check('colour-family');
        await view.check('inspiration');
        await view.click(legalInMenu);

        expect(view.listedNames()).toEqual([
            'Colour family',
            'Product Detail',
        ]);
        expect(view.checkedNames()).toEqual(['Colour family']);

        await view.click(legalInMenu);

        expect(view.labelService.unassign).toHaveBeenCalledWith(LEGAL_ID, ['colour-family']);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the list of the workspace that got the selected items', async () => {
        const view = await mountWithSelection();
        const inSpring = [{ id: SPRING_ID, name: 'Spring collection 2027', change: null }];
        view.addLayouts.mockImplementationOnce(() => {
            view.server.items = [
                { ...colourFamily, workspaces: inSpring },
                { ...inspiration, workspaces: inSpring },
                productDetail,
            ];

            return Promise.resolve([
                'colour-family',
                'inspiration',
            ]);
        });

        await view.check('colour-family');
        await view.check('inspiration');
        await view.click(`.sw-experience-studio-overview-bulk-bar__workspace[data-workspace="${SPRING_ID}"]`);

        expect(view.addLayouts).toHaveBeenCalledWith(SPRING_ID, [
            'colour-family',
            'inspiration',
        ]);
        expect(view.route.query).toEqual({ workspace: SPRING_ID });
        expect(view.listedNames()).toEqual([
            'Colour family',
            'Inspiration',
        ]);
        expect(view.bulkCount().exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the list of a new workspace that the merchant created from the selected items', async () => {
        const view = await mountWithSelection();

        await view.check('colour-family');
        await view.check('inspiration');
        await view.click('.sw-experience-studio-overview-bulk-bar__new-workspace');

        const inService = [{ id: SERVICE_ID, name: 'Service pages', change: null }];
        view.server.workspaces = [
            ...view.server.workspaces,
            servicePages,
        ];
        view.server.items = [
            { ...colourFamily, workspaces: inService },
            { ...inspiration, workspaces: inService },
            productDetail,
        ];
        await view.click('.workspace-modal-stub');

        expect(view.route.query).toEqual({ workspace: SERVICE_ID });
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain('Service pages');
        expect(view.listedNames()).toEqual([
            'Colour family',
            'Inspiration',
        ]);
    });
});
