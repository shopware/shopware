import type { ContentElementNode } from 'src/core/service/content-element.types';
import type {
    ContentLayoutDraftDuplicatePayload,
    ContentLayoutDraftMutationResponse,
    ContentSystemViolation,
} from 'src/core/service/api/content-system-layout-draft-mutation.api.service';
import detailComponent from '../index';
import '../../../store/experience-studio-editor.store';

const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

function deferred<T>() {
    let resolve!: (value: T) => void;
    let reject!: (reason: unknown) => void;
    const promise = new Promise<T>((resolvePromise, rejectPromise) => {
        resolve = resolvePromise;
        reject = rejectPromise;
    });

    return { promise, resolve, reject };
}

function response(layout: ContentElementNode[], affectedElementId: string): ContentLayoutDraftMutationResponse {
    return {
        layout,
        affectedElementIds: [affectedElementId],
        diagnostics: { wellFormed: true, resolvable: true, violations: [] },
        resolutions: {},
        orphaned: [],
        droppedWiring: [],
        droppedProperties: {},
    };
}

function createEditor(duplicateElement: jest.Mock) {
    const layouts = [
        { id: 'layout-a', name: 'A', rootSource: 'product', layout: [{ id: 'a', component: 'Sw:Content:Text' }] },
        { id: 'layout-b', name: 'B', rootSource: 'category', layout: [{ id: 'b', component: 'Sw:Content:Text' }] },
    ];
    const editorStore = Shopware.Store.get('experienceStudioEditor');
    editorStore.initialize('layout-a');
    const editor = {
        layout: layouts[0],
        activeFrameId: 'layout-a',
        get activeLayoutId(): string | null {
            return this.frames.find((frame) => frame.id === this.activeFrameId)?.layoutId ?? null;
        },
        openLayouts: layouts.map((layout) => ({
            id: layout.id,
            layout,
        })),
        frames: layouts.map((layout) => ({
            id: layout.id,
            layoutId: layout.id,
            selectedElementId: null as string | null,
            viewport: 'desktop',
            previewEntityId: null,
        })),
        allowSave: true,
        selectedElementId: 'a' as string | null,
        currentViewport: 'desktop',
        previewEntityId: null,
        elementSettingsWidth: 320,
        isLoading: false,
        pendingMutationCount: 0,
        pendingElementOperations: [] as Array<{ elementId: string; operation: string }>,
        mutationQueue: Promise.resolve(),
        diagnostics: [] as ContentSystemViolation[],
        showDiagnostics: false,
        diagnoseRequestSequence: 0,
        latestDiagnoseRequestId: 0,
        editorStore,
        get canUndo() {
            return editorStore.canUndo;
        },
        $refs: { experienceStudioCanvas: { closeSettingsPanel: jest.fn(), openSettingsPanel: jest.fn() } },
        draftMutationService: () => ({ duplicateElement }),
        getLayoutRootSource: methods.getLayoutRootSource,
        resolveMutationRootSource: methods.resolveMutationRootSource,
        createDraftMutationPayload: methods.createDraftMutationPayload,
        requestDraftMutation: methods.requestDraftMutation,
        executeStructuralDraftMutation: methods.executeStructuralDraftMutation,
        whileElementOperationPending: methods.whileElementOperationPending,
        syncActiveLayoutState: methods.syncActiveLayoutState,
        activateLayout: methods.activateLayout,
        activateFrame: methods.activateFrame,
        getLayoutFrameId: methods.getLayoutFrameId,
        clearInvalidFrameSelections: methods.clearInvalidFrameSelections,
        onUndo: methods.onUndo,
        scheduleDiagnoseLayout: jest.fn(),
        diagnoseLayout: jest.fn(),
        notifyMutationError: jest.fn(),
        extractMutationErrorCodes: jest.fn().mockReturnValue([]),
    };

    return { editor, layouts, editorStore };
}

describe('structural mutations keep their originating layout', () => {
    beforeEach(() => {
        Shopware.Store.get('experienceStudioEditor').reset();
    });

    it('clears both preview selections when switching frames of the same layout', () => {
        const { editor } = createEditor(jest.fn());
        editor.frames.push({ ...editor.frames[0], id: 'second-preview', selectedElementId: 'a' });

        editor.activateFrame('second-preview');
        expect(editor.selectedElementId).toBeNull();
        editor.activateFrame('layout-a');

        expect(editor.selectedElementId).toBeNull();
        expect(editor.frames.every((frame) => frame.selectedElementId === null)).toBe(true);
        expect(editor.$refs.experienceStudioCanvas.closeSettingsPanel).toHaveBeenCalledTimes(2);
        expect(editor.$refs.experienceStudioCanvas.openSettingsPanel).not.toHaveBeenCalled();
    });

    it('updates the shared draft without changing another active preview selection when a response arrives', async () => {
        const pending = deferred<ContentLayoutDraftMutationResponse>();
        const { editor, layouts, editorStore } = createEditor(jest.fn().mockReturnValue(pending.promise));
        editor.frames.push({ ...editor.frames[0], id: 'second-preview' });
        const mutation = methods.onDuplicateElement.call(editor, 'a');
        await flushPromises();
        editor.activateFrame('second-preview');
        editor.selectedElementId = 'a';
        editor.syncActiveLayoutState();
        const updated = [...layouts[0].layout, { id: 'a-copy', component: 'Sw:Content:Text' }];

        pending.resolve(response(updated, 'a-copy'));
        await mutation;

        expect(layouts[0].layout).toEqual(updated);
        expect(editor.selectedElementId).toBe('a');
        expect(editor.activeFrameId).toBe('second-preview');
        expect(editorStore.historyByLayoutId['layout-a'].past).toHaveLength(1);
        expect(editor.pendingMutationCount).toBe(0);
    });

    it('keeps a pending edit when its source preview closes while another preview still references the layout', async () => {
        const pending = deferred<ContentLayoutDraftMutationResponse>();
        const { editor, layouts, editorStore } = createEditor(jest.fn().mockReturnValue(pending.promise));
        editor.frames.push({ ...editor.frames[0], id: 'second-preview' });
        const mutation = methods.onDuplicateElement.call(editor, 'a');
        await flushPromises();
        editor.frames = editor.frames.filter((frame) => frame.id !== 'layout-a');
        editor.activateFrame('second-preview');

        pending.resolve(response([...layouts[0].layout, { id: 'copy', component: 'Sw:Content:Text' }], 'copy'));
        await mutation;

        expect(layouts[0].layout.map((element) => element.id)).toEqual(['a', 'copy']);
        expect(editor.selectedElementId).toBeNull();
        expect(editorStore.canUndoLayout('layout-a')).toBe(true);
    });

    it('applies a background response and undo history to its origin without changing the active selection or diagnostics', async () => {
        const pending = deferred<ContentLayoutDraftMutationResponse>();
        const duplicateElement = jest.fn().mockReturnValue(pending.promise);
        const { editor, layouts, editorStore } = createEditor(duplicateElement);
        const originalA = Shopware.Utils.object.cloneDeep(layouts[0].layout);
        const originalB = Shopware.Utils.object.cloneDeep(layouts[1].layout);
        const mutation = methods.onDuplicateElement.call(editor, 'a');
        await flushPromises();
        editor.activateLayout('layout-b');
        editor.selectedElementId = 'b';
        editor.showDiagnostics = true;
        const activeDiagnostics = editor.diagnostics;
        const diagnosticRequestId = editor.latestDiagnoseRequestId;
        const updatedA = [...originalA, { id: 'a-copy', component: 'Sw:Content:Text' }];

        pending.resolve(response(updatedA, 'a-copy'));
        await mutation;
        await editor.mutationQueue;

        expect(layouts[0].layout).toEqual(updatedA);
        expect(layouts[1].layout).toEqual(originalB);
        expect(editor.activeLayoutId).toBe('layout-b');
        expect(editor.selectedElementId).toBe('b');
        expect(editor.frames[0].selectedElementId).toBeNull();
        expect(editor.diagnostics).toBe(activeDiagnostics);
        expect(editor.showDiagnostics).toBe(true);
        expect(editor.latestDiagnoseRequestId).toBe(diagnosticRequestId);
        expect(editorStore.activeLayoutId).toBe('layout-b');
        expect(editorStore.canUndoLayout('layout-a')).toBe(true);
        expect(editorStore.canUndoLayout('layout-b')).toBe(false);
        expect(editor.pendingMutationCount).toBe(0);
        expect(editor.isLoading).toBe(false);

        methods.onFrameUndo.call(editor, 'layout-a');
        expect(layouts[0].layout).toEqual(originalA);
        expect(layouts[1].layout).toEqual(originalB);
    });

    it('keeps queued operations on their originating tree and root source after switching layouts', async () => {
        const pending = deferred<ContentLayoutDraftMutationResponse>();
        let sequence = 1;
        const duplicateElement = jest
            .fn<Promise<ContentLayoutDraftMutationResponse>, [ContentLayoutDraftDuplicatePayload]>()
            .mockImplementationOnce(() => pending.promise)
            .mockImplementation((payload: ContentLayoutDraftDuplicatePayload) => {
                const copyId = `copy-${++sequence}`;
                return Promise.resolve(response([...payload.layout, { id: copyId, component: 'Sw:Content:Text' }], copyId));
            });
        const { editor, layouts, editorStore } = createEditor(duplicateElement);
        const first = methods.onDuplicateElement.call(editor, 'a');
        const second = methods.onDuplicateElement.call(editor, 'a');
        editor.activateLayout('layout-b');
        const third = methods.onDuplicateElement.call(editor, 'b');
        await flushPromises();
        expect(duplicateElement).toHaveBeenCalledTimes(1);

        pending.resolve(response([...layouts[0].layout, { id: 'copy-1', component: 'Sw:Content:Text' }], 'copy-1'));
        await Promise.all([first, second, third]);
        await editor.mutationQueue;

        expect(
            duplicateElement.mock.calls.map(([payload]: [ContentLayoutDraftDuplicatePayload]) => payload.rootSource),
        ).toEqual([
            'product',
            'product',
            'category',
        ]);
        expect(duplicateElement).toHaveBeenNthCalledWith(
            2,
            expect.objectContaining({
                layout: [
                    { id: 'a', component: 'Sw:Content:Text' },
                    { id: 'copy-1', component: 'Sw:Content:Text' },
                ],
            }),
        );
        expect(layouts[0].layout.map((element) => element.id)).toEqual(['a', 'copy-1', 'copy-2']);
        expect(layouts[1].layout.map((element) => element.id)).toEqual(['b', 'copy-3']);
        expect(editorStore.historyByLayoutId['layout-a'].past).toHaveLength(2);
        expect(editorStore.historyByLayoutId['layout-b'].past).toHaveLength(1);
        expect(editorStore.activeLayoutId).toBe('layout-b');
    });

    it('ignores a late response after its originating layout is closed and reopened', async () => {
        const pending = deferred<ContentLayoutDraftMutationResponse>();
        const { editor, layouts, editorStore } = createEditor(jest.fn().mockReturnValue(pending.promise));
        const mutation = methods.onDuplicateElement.call(editor, 'a');
        await flushPromises();
        editor.activateLayout('layout-b');
        const reopened = { ...layouts[0], layout: [{ id: 'reopened-a', component: 'Sw:Content:Text' }] };
        editor.openLayouts[0] = { ...editor.openLayouts[0], layout: reopened };
        editorStore.removeLayout('layout-a');
        editorStore.initialize('layout-a');
        editorStore.initialize('layout-b');

        pending.resolve(response([{ id: 'stale-copy', component: 'Sw:Content:Text' }], 'stale-copy'));
        await mutation;
        await editor.mutationQueue;

        expect(reopened.layout).toEqual([{ id: 'reopened-a', component: 'Sw:Content:Text' }]);
        expect(layouts[1].layout).toEqual([{ id: 'b', component: 'Sw:Content:Text' }]);
        expect(editorStore.canUndoLayout('layout-a')).toBe(false);
        expect(editorStore.canUndoLayout('layout-b')).toBe(false);
        expect(editor.activeLayoutId).toBe('layout-b');
        expect(editor.pendingMutationCount).toBe(0);
    });

    it('keeps both layouts and histories unchanged when a background request fails', async () => {
        const pending = deferred<ContentLayoutDraftMutationResponse>();
        const { editor, layouts, editorStore } = createEditor(jest.fn().mockReturnValue(pending.promise));
        const original = Shopware.Utils.object.cloneDeep(layouts);
        const mutation = methods.onDuplicateElement.call(editor, 'a');
        await flushPromises();
        editor.activateLayout('layout-b');
        editor.selectedElementId = 'b';

        pending.reject(new Error('Request failed'));
        await mutation;
        await editor.mutationQueue;

        expect(layouts).toEqual(original);
        expect(editor.selectedElementId).toBe('b');
        expect(editorStore.canUndoLayout('layout-a')).toBe(false);
        expect(editorStore.canUndoLayout('layout-b')).toBe(false);
        expect(editor.notifyMutationError).toHaveBeenCalledTimes(1);
        expect(editor.isLoading).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: the tree changes only once the server answers,
     * so a skeleton shows where a delete, duplicate or move lands instead of a stale or guessed tree.
     */
    describe('pending duplicates and deletes', () => {
        /** @behavior */
        it('lists a move with its target as pending and keeps the moved element selected', async () => {
            const pending = deferred<ContentLayoutDraftMutationResponse>();
            const { editor, layouts } = createEditor(jest.fn());
            editor.draftMutationService = () => ({ moveElement: jest.fn().mockReturnValue(pending.promise) }) as never;
            Object.assign(editor, { normalizeMoveIndex: () => null });
            const mutation = methods.onMoveElement.call(editor, {
                elementId: 'a',
                newParentElementId: null,
                newSlotName: null,
                newIndex: null,
            });
            await flushPromises();

            expect(editor.pendingElementOperations).toEqual([
                {
                    elementId: 'a',
                    operation: 'move',
                    target: { parentElementId: null, slotName: null, index: null },
                },
            ]);

            pending.resolve(response(layouts[0].layout, 'a'));
            await mutation;

            expect(editor.pendingElementOperations).toEqual([]);
            expect(editor.selectedElementId).toBe('a');
        });

        /** @behavior */
        it('lists a duplicate as pending until its response is applied', async () => {
            const pending = deferred<ContentLayoutDraftMutationResponse>();
            const { editor, layouts } = createEditor(jest.fn().mockReturnValue(pending.promise));
            const mutation = methods.onDuplicateElement.call(editor, 'a');
            await flushPromises();

            expect(editor.pendingElementOperations).toEqual([{ elementId: 'a', operation: 'duplicate' }]);

            pending.resolve(response([...layouts[0].layout, { id: 'a-copy', component: 'Sw:Content:Text' }], 'a-copy'));
            await mutation;

            expect(editor.pendingElementOperations).toEqual([]);
        });

        /** @behavior */
        it('lists a delete as pending and clears it when the request fails', async () => {
            const pending = deferred<ContentLayoutDraftMutationResponse>();
            const { editor, layouts } = createEditor(jest.fn());
            const removeElement = jest.fn().mockReturnValue(pending.promise);
            editor.draftMutationService = () => ({ removeElement }) as never;
            const original = Shopware.Utils.object.cloneDeep(layouts);
            const mutation = methods.onDeleteElement.call(editor, 'a');
            await flushPromises();

            expect(removeElement).toHaveBeenCalledTimes(1);
            expect(editor.pendingElementOperations).toEqual([{ elementId: 'a', operation: 'delete' }]);

            pending.reject(new Error('Request failed'));
            await mutation;

            expect(editor.pendingElementOperations).toEqual([]);
            expect(layouts).toEqual(original);
            expect(editor.notifyMutationError).toHaveBeenCalledTimes(1);
        });

        /** @characterization */
        it('clears only its own entry while a queued operation on the same element still waits', async () => {
            const first = deferred<ContentLayoutDraftMutationResponse>();
            const duplicateElement = jest
                .fn()
                .mockReturnValueOnce(first.promise)
                .mockImplementation((payload: ContentLayoutDraftDuplicatePayload) =>
                    Promise.resolve(response(payload.layout, 'copy-2')),
                );
            const { editor, layouts } = createEditor(duplicateElement);
            const firstMutation = methods.onDuplicateElement.call(editor, 'a');
            const secondMutation = methods.onDuplicateElement.call(editor, 'a');
            await flushPromises();

            expect(editor.pendingElementOperations).toHaveLength(2);

            first.resolve(response([...layouts[0].layout, { id: 'copy-1', component: 'Sw:Content:Text' }], 'copy-1'));
            await firstMutation;

            expect(editor.pendingElementOperations).toEqual([{ elementId: 'a', operation: 'duplicate' }]);

            await secondMutation;

            expect(editor.pendingElementOperations).toEqual([]);
        });

        /** @characterization */
        it.each([
            ['keeps a selection the delete leaves in the layout', 'kept', 'kept'],
            ['clears a selection the delete removes', 'a', null],
            ['keeps an empty selection empty', null, null],
        ])('%s once the delete is applied', async (_label, selectedElementId, expectedSelection) => {
            const { editor, layouts } = createEditor(jest.fn());
            const kept = { id: 'kept', component: 'Sw:Content:Text' };
            layouts[0].layout = [...layouts[0].layout, kept];
            editor.selectedElementId = selectedElementId;
            editor.draftMutationService = () =>
                ({ removeElement: jest.fn().mockResolvedValue(response([kept], 'a')) }) as never;

            await methods.onDeleteElement.call(editor, 'a');

            expect(layouts[0].layout).toEqual([kept]);
            expect(editor.selectedElementId).toBe(expectedSelection);
            expect(editor.pendingElementOperations).toEqual([]);
        });

        /** @characterization */
        it('keeps the selection when a duplicate reports no affected element', async () => {
            const { editor, layouts } = createEditor(jest.fn());
            editor.draftMutationService = () =>
                ({
                    duplicateElement: jest
                        .fn()
                        .mockResolvedValue({ ...response(layouts[0].layout, 'a'), affectedElementIds: [] }),
                }) as never;

            await methods.onDuplicateElement.call(editor, 'a');

            expect(editor.selectedElementId).toBe('a');
        });

        /** @characterization */
        it('lists nothing as pending for an operation that is not allowed', async () => {
            const { editor } = createEditor(jest.fn());
            editor.allowSave = false;

            await methods.onDuplicateElement.call(editor, 'a');
            await methods.onDeleteElement.call(editor, 'a');

            expect(editor.pendingElementOperations).toEqual([]);
        });
    });
});
