import detailComponent from './index';

const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;
const computed = (detailComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> }).computed;

function createEditor() {
    const layout = {
        id: 'layout-1',
        name: 'Layout',
        rootSource: 'product',
        layout: [{ id: 'text', component: 'Sw:Content:Text' }],
        rootAssociations: ['manufacturer.media'],
    };
    const openLayout = { id: layout.id, layout, savedState: '', isNew: false, isSaving: false, hasConflict: false };
    const editor = {
        layout,
        activeLayoutId: layout.id,
        frames: [],
        allowSave: true,
        isLoading: false,
        isSavingAll: false,
        isWorkspaceTransitioning: false,
        pendingMutationCount: 0,
        selectedElementId: null as string | null,
        showDiagnostics: false,
        diagnostics: [],
        openLayouts: [openLayout],
        $refs: {},
        editorStore: { removeLayout: jest.fn(), initialize: jest.fn() },
        getLayoutRootSource: methods.getLayoutRootSource,
        serializeLayoutState: methods.serializeLayoutState,
        isLayoutDirty: methods.isLayoutDirty,
        isLayoutDiscardable: methods.isLayoutDiscardable,
        diagnoseLayout: jest.fn(),
    };
    openLayout.savedState = methods.serializeLayoutState.call(editor, layout) as string;

    return { editor, layout, openLayout };
}

describe('Experience Studio layout root associations', () => {
    /** @characterization */
    it('counts a changed root association list as a change of the layout', () => {
        const { editor, layout, openLayout } = createEditor();
        expect(methods.isLayoutDirty.call(editor, openLayout)).toBe(false);

        layout.rootAssociations = [
            'manufacturer.media',
            'cover',
        ];

        expect(methods.isLayoutDirty.call(editor, openLayout)).toBe(true);
        expect(computed.changedLayouts.call(editor)).toEqual([{ id: 'layout-1', name: 'Layout' }]);
    });

    /** @characterization */
    it('restores the saved root association list when the layout is discarded', async () => {
        const { editor, layout, openLayout } = createEditor();
        layout.rootAssociations = ['cover'];

        await methods.onDiscardLayout.call(editor, 'layout-1');

        expect(layout.rootAssociations).toEqual(['manufacturer.media']);
        expect(methods.isLayoutDirty.call(editor, openLayout)).toBe(false);
    });
});
