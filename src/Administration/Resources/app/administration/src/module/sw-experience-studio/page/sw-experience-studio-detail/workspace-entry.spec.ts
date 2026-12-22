import type { RouteLocationNormalized } from 'vue-router';
import detailComponent from './index';

const component = detailComponent as unknown as {
    created: () => void;
    beforeRouteUpdate: (to: RouteLocationNormalized) => boolean;
    computed: Record<string, (...args: unknown[]) => unknown>;
    methods: Record<string, (...args: unknown[]) => unknown>;
};

function createEditor(params: Record<string, string> = {}) {
    return {
        $route: { params },
        workspaceStore: { activate: jest.fn(), activeWorkspace: null as { id: string } | null },
        openWorkspace: jest.fn(),
        loadElementTypes: jest.fn(),
        loadStyleOptions: jest.fn(),
        loadLayoutPresets: jest.fn(),
        ensureLayoutTypesLoaded: component.methods.ensureLayoutTypesLoaded,
        loadLayoutTypes: component.methods.loadLayoutTypes,
        entityTypeService: () => ({ getEntityTypes: () => Promise.resolve(['product']) }),
        availableLayoutTypes: [] as string[],
        layoutTypesRequest: null as Promise<void> | null,
        layoutTypeLoadError: null as string | null,
        isLoadingLayoutTypes: false,
        loadMappingCandidates: jest.fn(),
        onHistoryKeydown: jest.fn(),
        pendingLinkedLayoutId: null as string | null,
        isWorkspacePickerOpen: false,
    };
}

describe('Experience Studio workspace entry', () => {
    let collapseSidebar: jest.SpyInstance;

    beforeEach(() => {
        collapseSidebar = jest.spyOn(Shopware.Store.get('adminMenu'), 'collapseSidebar').mockImplementation(() => {});
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    it('requires workspace selection when opening the studio', () => {
        const editor = createEditor();
        component.created.call(editor);

        expect(editor.workspaceStore.activate).toHaveBeenCalledWith(null);
        expect(editor.isWorkspacePickerOpen).toBe(true);
        expect(editor.openWorkspace).not.toHaveBeenCalled();
    });

    it('collapses the Administration menu when the studio is entered', () => {
        component.created.call(createEditor());

        expect(collapseSidebar).toHaveBeenCalledTimes(1);
    });

    it('loads the entity types when the studio is entered', async () => {
        const editor = createEditor();
        component.created.call(editor);
        await flushPromises();

        expect(editor.availableLayoutTypes).toEqual(['product']);
    });

    it('opens a workspace directly when its ID is in the route', () => {
        const editor = createEditor({ workspaceId: 'workspace-1' });
        component.created.call(editor);

        expect(editor.openWorkspace).toHaveBeenCalledWith('workspace-1');
        expect(editor.isWorkspacePickerOpen).toBe(false);
    });

    /**
     * The store still names the workspace of the previous visit while the canvas of a new editor is empty. A save
     * while the workspace of the route loads, or after it failed to load, removed all frames of the previous one.
     * @characterization
     */
    it('drops the workspace of the previous visit before it opens the workspace of the route', () => {
        const editor = createEditor({ workspaceId: 'workspace-b' });
        editor.workspaceStore.activeWorkspace = { id: 'workspace-a' };
        component.created.call(editor);

        expect(editor.workspaceStore.activate).toHaveBeenCalledWith(null);
        expect(editor.workspaceStore.activate.mock.invocationCallOrder[0]).toBeLessThan(
            editor.openWorkspace.mock.invocationCallOrder[0],
        );
    });

    it('holds a linked layout until the user selects a workspace', () => {
        const editor = createEditor({ id: 'linked-layout' });
        component.created.call(editor);

        expect(editor.pendingLinkedLayoutId).toBe('linked-layout');
        expect(editor.isWorkspacePickerOpen).toBe(true);
        expect(component.computed.layoutId.call({ activeLayoutId: null, $route: editor.$route })).toBe('');
    });

    it('opens a linked layout inside the active workspace on navigation', () => {
        const editor = { workspaceStore: { activeWorkspace: { id: 'workspace' } }, openLayoutById: jest.fn() };
        const destination = {
            name: 'sw.experience.studio.detail',
            params: { id: 'linked-layout' },
        } as unknown as RouteLocationNormalized;

        expect(component.beforeRouteUpdate.call(editor, destination)).toBe(false);
        expect(editor.openLayoutById).toHaveBeenCalledWith('linked-layout');
    });

    it('does not create a standalone layout without a workspace', () => {
        const editor = {
            allowCreate: true,
            workspaceStore: { activeWorkspace: null },
            layoutRepository: { create: jest.fn() },
        };
        component.methods.onCreateWizardComplete.call(editor, { name: 'New layout', type: 'category' });

        expect(editor.layoutRepository.create).not.toHaveBeenCalled();
    });

    it('creates and activates a new unsaved layout in the current workspace', async () => {
        const layout = { id: 'new-layout', name: '', rootSource: '', layout: [] };
        const editor = {
            allowCreate: true,
            workspaceStore: { activeWorkspace: { id: 'workspace' } },
            layoutRepository: { create: jest.fn().mockReturnValue(layout) },
            openLayouts: [] as Array<{ id: string; isNew: boolean }>,
            createOpenLayoutState: component.methods.createOpenLayoutState,
            createPreviewFrame: component.methods.createPreviewFrame,
            frames: [],
            serializeLayoutState: component.methods.serializeLayoutState,
            getLayoutRootSource: (item: typeof layout) => item.rootSource,
            isCreateLayoutModalOpen: true,
            activateLayout: jest.fn(),
            applyPreviewContextDefaults: jest.fn(),
            loadDefaultPreviewEntity: jest.fn(),
            editorStore: { initialize: jest.fn() },
            syncActiveLayoutState: jest.fn(),
            $nextTick: (callback: () => void) => Promise.resolve().then(callback),
            $refs: { experienceStudioCanvas: { fitCanvasToFrame: jest.fn() } },
        };
        component.methods.onCreateWizardComplete.call(editor, { name: 'New layout', type: 'category' });
        await flushPromises();

        expect(layout).toMatchObject({ name: 'New layout', rootSource: 'category', version: '1.0.0', layout: [] });
        expect(editor.openLayouts).toEqual([expect.objectContaining({ id: 'new-layout', layout, isNew: true })]);
        expect(editor.activateLayout).toHaveBeenCalledWith('new-layout');
        expect(editor.isCreateLayoutModalOpen).toBe(false);
        expect(editor.$refs.experienceStudioCanvas.fitCanvasToFrame).toHaveBeenCalledTimes(1);
    });

    it('does not open or complete creation without the creator privilege', () => {
        const editor = {
            allowCreate: false,
            workspaceStore: { activeWorkspace: { id: 'workspace' } },
            layoutRepository: { create: jest.fn() },
            createWizardName: 'Previous name',
            createWizardSelectedType: 'category',
            isCreateLayoutModalOpen: false,
        };

        component.methods.onOpenCreateLayout.call(editor);
        expect(editor.isCreateLayoutModalOpen).toBe(false);
        expect(editor.createWizardName).toBe('Previous name');
        expect(editor.createWizardSelectedType).toBe('category');
        component.methods.onCreateWizardComplete.call(editor, { name: 'Unauthorized layout', type: 'category' });
        expect(editor.layoutRepository.create).not.toHaveBeenCalled();
    });

    it.each([false, true])(
        'clears the active layout after deleting its last frame (other layout remains: %s)',
        (hasOtherLayout) => {
            const editor = {
                openLayouts: hasOtherLayout ? [{ id: 'deleted' }, { id: 'remaining' }] : [{ id: 'deleted' }],
                frames: hasOtherLayout
                    ? [
                          { id: 'deleted-frame', layoutId: 'deleted' },
                          { id: 'remaining-frame', layoutId: 'remaining' },
                      ]
                    : [{ id: 'deleted-frame', layoutId: 'deleted' }],
                activeFrameId: 'deleted-frame',
                activeLayoutId: 'deleted',
                layout: { id: 'deleted' },
                selectedElementId: 'element',
                isLayoutPickerOpen: true,
                workspaceStore: { activeWorkspace: { id: 'workspace' } },
                editorStore: { activeLayoutId: 'deleted', removeLayout: jest.fn() },
                deactivateFrame: component.methods.deactivateFrame,
                $refs: { experienceStudioCanvas: { closePanel: jest.fn() } },
            };

            component.methods.removeOpenLayout.call(editor, 'deleted');

            expect(editor.openLayouts).toEqual(hasOtherLayout ? [{ id: 'remaining' }] : []);
            expect(editor.frames).toEqual(hasOtherLayout ? [{ id: 'remaining-frame', layoutId: 'remaining' }] : []);
            expect(editor.activeFrameId).toBeNull();
            expect(editor.layout).toBeNull();
            expect(editor.selectedElementId).toBeNull();
            expect(editor.isLayoutPickerOpen).toBe(true);
            expect(editor.editorStore.activeLayoutId).toBeNull();
            expect(editor.editorStore.removeLayout).toHaveBeenCalledWith('deleted');
            expect(editor.$refs.experienceStudioCanvas.closePanel).toHaveBeenCalledTimes(1);
        },
    );
});
