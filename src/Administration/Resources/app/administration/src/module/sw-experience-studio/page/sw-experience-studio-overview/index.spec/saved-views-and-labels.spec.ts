import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import { mountOverview, overviewItem } from './overview-page.fixtures';
import type { OverviewSetup } from './overview-page.fixtures';

const LEGAL_ID = 'a'.repeat(32);
const AUTUMN_ID = 'b'.repeat(32);
const legal: ContentSystemLayoutLabel = { id: LEGAL_ID, name: 'Legal', color: 'teal', itemCount: 2 };
const autumn: ContentSystemLayoutLabel = { id: AUTUMN_ID, name: 'Autumn 2026', color: 'orange', itemCount: 1 };

const imprint = overviewItem({ name: 'Imprint', labelIds: [LEGAL_ID] });
const oldCampaign = overviewItem({ name: 'Old campaign', unused: true, labelIds: [AUTUMN_ID] });
const productDetail = overviewItem({ name: 'Product Detail', kind: 'product', usage: 12, labelIds: [LEGAL_ID] });

function savedView(overrides: Partial<ContentSystemLayoutOverviewSavedView>): ContentSystemLayoutOverviewSavedView {
    return {
        id: 'offline-pages',
        name: 'Offline pages',
        shared: false,
        isOwner: true,
        state: {
            baseView: 'all',
            filter: { kinds: ['landing_page'], statuses: [], recent: false, unused: true },
            sort: { field: 'name', direction: 'asc' },
            columns: [
                'status',
                'lastEdit',
                'usage',
                'kind',
                'created',
            ],
        },
        createdAt: '2026-12-01T10:00:00.000+00:00',
        updatedAt: null,
        ...overrides,
    };
}

/**
 * Mounts the Overview with the lists of the saved views and the labels, the labels of the details and the filter
 * menu. The label menu emits what the merchant can choose, and the server adds or removes the labels.
 */
async function mountWithLabels(setup: Partial<OverviewSetup> = {}) {
    const view = await mountOverview({
        items: [
            imprint,
            oldCampaign,
            productDetail,
        ],
        parts: [
            'sw-experience-studio-overview-saved-view-list',
            'sw-experience-studio-overview-label-list',
            'sw-experience-studio-overview-label-chip',
            'sw-experience-studio-overview-item-labels',
            'sw-experience-studio-overview-filter-menu',
        ],
        stubs: {
            // Names the row the menu opens below, and how it is placed.
            'sw-experience-studio-overview-label-menu': {
                inheritAttrs: false,
                props: ['labels', 'items'],
                emits: ['assign', 'unassign', 'create'],
                computed: {
                    layoutIds(): string[] {
                        return (this as unknown as { items: { id: string }[] }).items.map((selected) => selected.id);
                    },
                },
                template: `<div
                    class="label-menu-stub"
                    :data-reference="$attrs.reference?.querySelector('dt')?.textContent"
                    :data-side-offset="$attrs['side-offset']"
                    :data-match-trigger-width="$attrs['match-trigger-width'] !== undefined"
                >
                    <button class="assign-stub" @click="$emit('assign', labels[0].id, layoutIds)"></button>
                    <button class="unassign-stub" @click="$emit('unassign', labels[0].id, layoutIds)"></button>
                    <button class="create-stub" @click="$emit('create', { name: 'Summer', color: 'pink' }, layoutIds)"></button>
                </div>`,
            },
            'sw-experience-studio-overview-saved-view-modal': {
                props: ['view', 'state'],
                emits: ['saved', 'close'],
                template: '<div class="saved-view-modal-stub" :data-state="JSON.stringify(state)"></div>',
            },
            'sw-experience-studio-overview-label-modal': {
                props: ['label', 'mode'],
                template: '<div class="label-modal-stub" :data-label="label ? label.id : \'\'" :data-mode="mode"></div>',
            },
        },
        ...setup,
    });

    view.labelService.assign.mockImplementation((payload: { labelId?: string; label?: { name: string; color: string } }) => {
        const label = payload.labelId === undefined ? { id: 'c'.repeat(32), ...payload.label } : { id: payload.labelId };

        return Promise.resolve({
            label,
            created: payload.labelId === undefined,
            assigned: 1,
            notAssigned: 0,
            notAssignedLayoutIds: [] as string[],
        });
    });
    view.labelService.unassign.mockResolvedValue({ unassigned: 1, notUnassigned: 0, notUnassignedLayoutIds: [] });

    return {
        ...view,
        columns: () => view.wrapper.findAll('thead th[data-column-head]').map((head) => head.attributes('data-column-head')),
    };
}

describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (saved views and labels)', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers to save a changed view and hands the filters, the sort order and the columns to the dialog', async () => {
        const view = await mountWithLabels();

        expect(view.wrapper.find('.sw-experience-studio-overview-toolbar__save-view').exists()).toBe(false);

        await view.click('[data-filter="kinds-landing_page"]');
        await view.click('[data-filter="unused"]');
        await view.click('.sw-experience-studio-overview-toolbar__save-view');

        const state = JSON.parse(view.wrapper.get('.saved-view-modal-stub').attributes('data-state') ?? '') as {
            baseView: string;
            filter: Record<string, unknown>;
        };

        expect(state.baseView).toBe('all');
        expect(state.filter).toMatchObject({ kinds: ['landing_page'], unused: true });
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the filters, the sort order and the columns of a saved view and does not offer to save it', async () => {
        const view = await mountWithLabels({ savedViews: [savedView({})] });

        await view.click('.sw-experience-studio-overview-saved-view-list [data-nav-item="offline-pages"]');

        expect(view.route.query).toEqual({
            kinds: 'landing_page',
            unused: '1',
            sort: 'name',
            direction: 'asc',
            columns: 'status,lastEdit,usage,kind,created',
            savedView: 'offline-pages',
        });
        expect(view.listedNames()).toEqual(['Old campaign']);
        expect(view.columns()).toContain('created');
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain('Offline pages');
        expect(view.wrapper.find('.sw-experience-studio-overview-nav__views .is--active').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-overview-toolbar__save-view').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-overview-toolbar__reset').exists()).toBe(false);
    });

    /**
     * The page sends the filters of the saved view and shows the items of the answer. The PHP tests of the listing
     * verify which items the filters list.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('resets a changed saved view to what it stores', async () => {
        const view = await mountWithLabels({ savedViews: [savedView({})] });

        await view.click('.sw-experience-studio-overview-saved-view-list [data-nav-item="offline-pages"]');
        await view.click('[data-pill="unused"] button');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ kinds: ['landing_page'], unused: false }),
        );
        expect(view.listedNames()).toEqual([
            'Imprint',
            'Old campaign',
        ]);

        await view.click('.sw-experience-studio-overview-toolbar__reset');

        expect(view.route.query.unused).toBe('1');
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ kinds: ['landing_page'], unused: true, sort: 'name', direction: 'asc' }),
        );
        expect(view.listedNames()).toEqual(['Old campaign']);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lets only the user who created a saved view rename, share or delete it @spec:ES-OVERVIEW-019', async () => {
        const view = await mountWithLabels({
            savedViews: [
                savedView({ id: 'own', name: 'Autumn campaign', shared: true }),
                savedView({ id: 'foreign', name: 'Winter campaign', shared: true, isOwner: false }),
            ],
        });
        const row = (id: string) =>
            view.wrapper.get(`.sw-experience-studio-overview-saved-view-list [data-nav-item="${id}"]`).element
                .parentElement as HTMLElement;

        expect(row('foreign').querySelector('[data-saved-view-action]')).toBeNull();
        expect(row('own').querySelector('[data-saved-view-action="edit"]')).not.toBeNull();

        await view.click('[data-saved-view-action="delete"]');
        await view.click('.sw-experience-studio-overview-confirm-delete-modal__confirm');

        expect(view.viewService.deleteView).toHaveBeenCalledWith('own');
        expect(view.viewService.getViews).toHaveBeenCalledTimes(2);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lists no labels while no label exists', async () => {
        const view = await mountWithLabels();

        expect(view.wrapper.find('.sw-experience-studio-overview-label-list').exists()).toBe(false);
        expect(view.wrapper.find('[data-filter^="labels-"]').exists()).toBe(false);
        expect(view.wrapper.find('[data-column-option="labels"]').exists()).toBe(false);
    });

    /**
     * The page sends the selected label and shows the items of the answer. The PHP tests of the listing verify which
     * items a label lists.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lists each label with the number of its items and shows the items of the selected label', async () => {
        const view = await mountWithLabels({
            labels: [
                autumn,
                legal,
            ],
        });

        expect(
            view.wrapper
                .findAll('.sw-experience-studio-overview-label-list .sw-experience-studio-overview-nav-group__row')
                .map((label) => label.text()),
        ).toEqual([
            'Autumn 2026 1',
            'Legal 2',
        ]);

        await view.click(`.sw-experience-studio-overview-label-list [data-nav-item="${LEGAL_ID}"]`);

        expect(view.columns()).toContain('labels');
        expect(view.wrapper.get('td[data-column="labels"]').text()).toBe('Legal');
        expect(view.route.query).toEqual({ label: LEGAL_ID });
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ labelId: LEGAL_ID }));
        expect(view.listedNames()).toEqual([
            'Imprint',
            'Product Detail',
        ]);
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain('Legal');
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain('(2)');
    });

    /**
     * The page sends the labels of the filter that exist and shows the items of the answer. The PHP tests of the
     * listing verify which items the labels list.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('filters by labels: one of the selected labels is enough, and a deleted label is no filter', async () => {
        const view = await mountWithLabels({
            labels: [
                autumn,
                legal,
            ],
            query: { labels: 'c'.repeat(32) },
        });

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ labelIds: [] }));
        expect(view.listedNames()).toHaveLength(3);
        expect(view.wrapper.find('.sw-experience-studio-overview-filter-pills__pill').exists()).toBe(false);

        await view.click(`[data-filter="labels-${AUTUMN_ID}"]`);

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ labelIds: [AUTUMN_ID] }),
        );
        expect(view.listedNames()).toEqual(['Old campaign']);

        await view.click(`[data-filter="labels-${LEGAL_ID}"]`);

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ labelIds: [AUTUMN_ID, LEGAL_ID] }),
        );
        expect(view.listedNames()).toHaveLength(3);

        await view.click('[data-filter="kinds-product"]');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ labelIds: [AUTUMN_ID, LEGAL_ID], kinds: ['product'] }),
        );
        expect(view.listedNames()).toEqual(['Product Detail']);
    });

    /**
     * Without the labels, the Overview cannot tell which label of the filter a user deleted. The list was filtered by
     * the labels without showing the filter, and the next change of a filter removed them from the route.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('keeps the label filter of the route while the labels cannot be loaded', async () => {
        const view = await mountWithLabels({ labels: [autumn], failingRequests: ['labels'], query: { labels: AUTUMN_ID } });

        expect(view.listedNames()).toEqual(['Old campaign']);
        expect(view.wrapper.find('.sw-experience-studio-overview-toolbar__reset').exists()).toBe(true);

        await view.click('[data-filter="kinds-landing_page"]');

        expect(view.route.query).toEqual({ labels: AUTUMN_ID, kinds: 'landing_page' });
        expect(view.listedNames()).toEqual(['Old campaign']);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('adds a label to the selected item and creates a label while adding it', async () => {
        const view = await mountWithLabels({ labels: [legal], query: { selected: 'old-campaign' } });

        expect(view.wrapper.get('[data-detail="labels"]').text()).not.toContain('Legal');

        await view.click('.assign-stub');

        expect(view.labelService.assign).toHaveBeenLastCalledWith({ layoutIds: ['old-campaign'], labelId: LEGAL_ID });
        expect(view.labelService.getLabels).toHaveBeenCalledTimes(2);
        expect(view.wrapper.get('[data-detail="labels"]').text()).toContain('Legal');
        expect(view.wrapper.find('.sw-experience-studio-overview-item-labels__error').exists()).toBe(false);

        await view.click('.create-stub');

        expect(view.labelService.assign).toHaveBeenLastCalledWith({
            layoutIds: ['old-campaign'],
            label: { name: 'Summer', color: 'pink' },
        });
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the Experience Studio design prototype in shopware/ux-prototypes, which the issue links.
     */
    it('opens the label menu of the details below the row of the labels, as wide as the row', async () => {
        const view = await mountWithLabels({ labels: [legal], query: { selected: 'old-campaign' } });
        const menu = view.wrapper.get('[data-detail="labels"] .label-menu-stub');

        expect(menu.attributes('data-reference')).toBe('sw-experience-studio.overview.label.title');
        expect(menu.attributes('data-side-offset')).toBe('4');
        expect(menu.attributes('data-match-trigger-width')).toBe('true');
    });

    /**
     * The details showed the label on an item that a different user deleted, and the list kept the item.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('loads the list again when the selected item does not exist any more as the merchant adds a label', async () => {
        const view = await mountWithLabels({ labels: [legal], query: { selected: 'old-campaign' } });
        view.labelService.assign.mockImplementationOnce(() => {
            view.server.items = [
                imprint,
                productDetail,
            ];

            return Promise.resolve({
                label: { id: LEGAL_ID },
                created: false,
                assigned: 0,
                notAssigned: 1,
                notAssignedLayoutIds: ['old-campaign'],
            });
        });

        await view.click('.assign-stub');

        expect(view.listedNames()).toEqual([
            'Imprint',
            'Product Detail',
        ]);
        expect(view.wrapper.find('.sw-experience-studio-overview-details').exists()).toBe(false);
        expect(view.labelService.getLabels).toHaveBeenCalledTimes(2);
    });

    /**
     * The list of a label kept an item after the merchant removed the label from it, while its number said otherwise.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('loads the list of a label again after the merchant removed the label from an item of it', async () => {
        const view = await mountWithLabels({ labels: [legal], query: { label: LEGAL_ID, selected: 'imprint' } });
        view.labelService.unassign.mockImplementationOnce(() => {
            view.server.items = [
                { ...imprint, labelIds: [] },
                oldCampaign,
                productDetail,
            ];

            return Promise.resolve({ unassigned: 1, notUnassigned: 0, notUnassignedLayoutIds: [] });
        });

        expect(view.listedNames()).toEqual([
            'Imprint',
            'Product Detail',
        ]);

        await view.click('.unassign-stub');

        expect(view.labelService.unassign).toHaveBeenCalledWith(LEGAL_ID, ['imprint']);
        expect(view.listedNames()).toEqual(['Product Detail']);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the labels to a viewer without the actions that change them', async () => {
        const view = await mountWithLabels({
            labels: [legal],
            query: { selected: 'imprint' },
            privileges: ['experience_studio.viewer'],
        });

        expect(view.wrapper.get('[data-detail="labels"]').text()).toContain('Legal');
        expect(view.wrapper.find('.assign-stub').exists()).toBe(false);
        expect(view.wrapper.find('[data-label-action]').exists()).toBe(false);
        expect(
            view.wrapper
                .find('.sw-experience-studio-overview-label-list .sw-experience-studio-overview-nav-group__create')
                .exists(),
        ).toBe(false);
    });
});
