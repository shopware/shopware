/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import { defineComponent } from 'vue';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';

const VIEWS = [
    { view: 'all', label: 'All', icon: 'regular-layout', count: 6 },
    { view: 'product', label: 'Products', icon: 'regular-products', count: 2 },
    { view: 'unused', label: 'Unused', icon: 'regular-eye-slash', count: 1 },
];

const SAVED_VIEW: ContentSystemLayoutOverviewSavedView = {
    id: 'c'.repeat(32),
    name: 'Published products',
    shared: false,
    isOwner: true,
    state: {
        baseView: 'product',
        filter: { kinds: [], statuses: ['published'], recent: false, unused: false },
        sort: null,
        columns: null,
    },
    createdAt: '2026-11-01T09:00:00.000+00:00',
    updatedAt: null,
};

const WORKSPACE: ContentSystemLayoutOverviewWorkspace = {
    id: 'a'.repeat(32),
    name: 'Spring collection 2027',
    itemCount: 2,
    createdAt: '2026-11-01T09:00:00.000+00:00',
    createdBy: null,
};

const LABEL: ContentSystemLayoutLabel = { id: 'b'.repeat(32), name: 'Sale', color: 'red', itemCount: 3 };

/** The lists of the panel bring their own rows and dialogs; their stand-ins only take the props and emit the events. */
const savedViewListStub = defineComponent({
    props: ['views', 'activeViewId'],
    emits: ['select', 'saved', 'deleted'],
    template: '<div class="saved-view-list-stub"></div>',
});

const workspaceListStub = defineComponent({
    props: [
        'workspaces',
        'activeWorkspaceId',
        'allowCreate',
        'allowRename',
        'allowDelete',
    ],
    emits: [
        'select',
        'created',
        'renamed',
        'deleted',
    ],
    template: '<div class="workspace-list-stub"></div>',
});

const labelListStub = defineComponent({
    props: ['labels', 'activeLabelId', 'allowEdit'],
    emits: ['select', 'changed'],
    template: '<div class="label-list-stub"></div>',
});

async function createWrapper(props: Record<string, unknown> = {}) {
    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-nav', { sync: true }), {
        props: { views: VIEWS, ...props },
        global: {
            stubs: {
                'sw-experience-studio-overview-nav-group': await wrapTestComponent(
                    'sw-experience-studio-overview-nav-group',
                    { sync: true },
                ),
                'sw-experience-studio-overview-saved-view-list': savedViewListStub,
                'sw-experience-studio-overview-workspace-list': workspaceListStub,
                'sw-experience-studio-overview-label-list': labelListStub,
                'mt-text': { props: ['as'], template: '<component :is="as"><slot /></component>' },
                'mt-icon': { props: ['name'], template: '<i :data-icon="name"></i>' },
            },
        },
    });

    const rows = () => wrapper.findAll('.sw-experience-studio-overview-nav__views [data-nav-item]');

    return {
        wrapper,
        rows,
        savedViewList: () => wrapper.findComponent(savedViewListStub),
        workspaceList: () => wrapper.findComponent(workspaceListStub),
        labelList: () => wrapper.findComponent(labelListStub),
    };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-nav', () => {
    /** @characterization */
    it('lists the views with their icon, name and number, and marks the active view', async () => {
        const { wrapper, rows } = await createWrapper({ activeView: 'product' });

        expect(wrapper.get('nav').attributes('aria-label')).toBe('sw-experience-studio.overview.viewsLabel');
        expect(wrapper.get('h1').text()).toBe('sw-experience-studio.overview.title');
        expect(rows().map((row) => row.attributes('data-nav-item'))).toEqual([
            'all',
            'product',
            'unused',
        ]);
        expect(rows().map((row) => row.text())).toEqual([
            'All 6',
            'Products 2',
            'Unused 1',
        ]);
        expect(rows().map((row) => row.get('[data-icon]').attributes('data-icon'))).toEqual([
            'regular-layout',
            'regular-products',
            'regular-eye-slash',
        ]);
        expect(rows().map((row) => row.attributes('aria-current'))).toEqual([
            undefined,
            'page',
            undefined,
        ]);
    });

    /**
     * The list shows something else, for example a workspace.
     * @characterization
     */
    it('marks no view without an active view', async () => {
        const { rows } = await createWrapper();

        expect(rows().map((row) => row.attributes('aria-current'))).toEqual([
            undefined,
            undefined,
            undefined,
        ]);
    });

    /** @characterization */
    it('tells which view the merchant selects', async () => {
        const { wrapper } = await createWrapper({ activeView: 'all' });

        await wrapper.get('[data-nav-item="unused"]').trigger('click');

        expect(wrapper.emitted('select-view')).toEqual([['unused']]);
    });

    /** @characterization */
    it('hands the saved views, the workspaces and the labels with the active one to their lists', async () => {
        const { savedViewList, workspaceList, labelList } = await createWrapper({
            savedViews: [SAVED_VIEW],
            activeSavedViewId: SAVED_VIEW.id,
            workspaces: [WORKSPACE],
            activeWorkspaceId: WORKSPACE.id,
            labels: [LABEL],
            activeLabelId: LABEL.id,
        });

        expect(savedViewList().props()).toEqual({ views: [SAVED_VIEW], activeViewId: SAVED_VIEW.id });
        expect(workspaceList().props()).toEqual(
            expect.objectContaining({ workspaces: [WORKSPACE], activeWorkspaceId: WORKSPACE.id }),
        );
        expect(labelList().props()).toEqual(expect.objectContaining({ labels: [LABEL], activeLabelId: LABEL.id }));
    });

    /** @characterization */
    it('hands empty lists without an active entry by default', async () => {
        const { savedViewList, workspaceList, labelList } = await createWrapper();

        expect(savedViewList().props()).toEqual({ views: [], activeViewId: null });
        expect(workspaceList().props()).toEqual(expect.objectContaining({ workspaces: [], activeWorkspaceId: null }));
        expect(labelList().props()).toEqual(expect.objectContaining({ labels: [], activeLabelId: null }));
    });

    /**
     * Editing covers the labels and creating and renaming a workspace; deleting a workspace has its own permission.
     * @characterization
     */
    it.each([
        ['no permission', {}, { create: false, rename: false, delete: false, editLabels: false }],
        ['the edit permission', { allowEdit: true }, { create: true, rename: true, delete: false, editLabels: true }],
        [
            'the delete permission',
            { allowDeleteWorkspace: true },
            { create: false, rename: false, delete: true, editLabels: false },
        ],
    ])('lets the lists change only what the user may change with %s', async (_case, props, allowed) => {
        const { workspaceList, labelList } = await createWrapper(props);

        expect(workspaceList().props()).toEqual(
            expect.objectContaining({
                allowCreate: allowed.create,
                allowRename: allowed.rename,
                allowDelete: allowed.delete,
            }),
        );
        expect(labelList().props('allowEdit')).toBe(allowed.editLabels);
    });

    /** @characterization */
    it('passes on what the merchant does in the saved views, the workspaces and the labels', async () => {
        const { wrapper, savedViewList, workspaceList, labelList } = await createWrapper();

        savedViewList().vm.$emit('select', SAVED_VIEW);
        savedViewList().vm.$emit('saved', SAVED_VIEW);
        savedViewList().vm.$emit('deleted', SAVED_VIEW);
        workspaceList().vm.$emit('select', WORKSPACE.id);
        workspaceList().vm.$emit('created', WORKSPACE.id);
        workspaceList().vm.$emit('renamed', WORKSPACE.id);
        workspaceList().vm.$emit('deleted', WORKSPACE.id);
        labelList().vm.$emit('select', LABEL.id);
        labelList().vm.$emit('changed');

        expect(wrapper.emitted()).toEqual(
            expect.objectContaining({
                'select-saved-view': [[SAVED_VIEW]],
                'saved-view-saved': [[SAVED_VIEW]],
                'saved-view-deleted': [[SAVED_VIEW]],
                'select-workspace': [[WORKSPACE.id]],
                'workspace-created': [[WORKSPACE.id]],
                'workspace-renamed': [[WORKSPACE.id]],
                'workspace-deleted': [[WORKSPACE.id]],
                'select-label': [[LABEL.id]],
                'labels-changed': [[]],
            }),
        );
        expect(wrapper.emitted('select-view')).toBeUndefined();
    });
});
