import detailComponent from './index';

const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

/** @sw-package discovery */
describe('Experience Studio workspace management', () => {
    it('renames the selected list entry without switching the active workspace', async () => {
        const activeWorkspace = { id: 'current', name: 'Current workspace' };
        const workspace = { id: 'other', name: 'Shared workspace' };
        const vm = {
            allowSave: true,
            workspaceStore: { activeWorkspace, rename: jest.fn().mockResolvedValue(undefined) },
            managedWorkspace: null,
            workspaceName: '',
            workspaceNameAction: null,
            isWorkspaceTransitioning: false,
            onCancelWorkspaceName: methods.onCancelWorkspaceName,
            createNotificationError: jest.fn(),
        };

        methods.onWorkspaceRename.call(vm, workspace);
        expect(vm.workspaceName).toBe('Shared workspace');
        expect(vm.workspaceNameAction).toBe('rename');
        vm.workspaceName = ' Renamed workspace ';
        await methods.onWorkspaceNameSubmit.call(vm);

        expect(vm.workspaceStore.rename).toHaveBeenCalledWith('other', 'Renamed workspace');
        expect(vm.workspaceStore.activeWorkspace).toBe(activeWorkspace);
        expect(vm.managedWorkspace).toBeNull();
        expect(vm.workspaceNameAction).toBeNull();
        expect(vm.isWorkspaceTransitioning).toBe(false);
        expect(vm.createNotificationError).not.toHaveBeenCalled();
    });

    it('keeps the rename dialog available when saving the new name fails', async () => {
        const workspace = { id: 'other', name: 'Shared workspace' };
        const vm = {
            allowSave: true,
            workspaceStore: { rename: jest.fn().mockRejectedValue(new Error('Save failed')) },
            managedWorkspace: workspace,
            workspaceName: 'New name',
            workspaceNameAction: 'rename',
            isWorkspaceTransitioning: false,
            onCancelWorkspaceName: jest.fn(),
            createNotificationError: jest.fn(),
            $t: (key: string) => key,
        };

        await methods.onWorkspaceNameSubmit.call(vm);

        expect(vm.managedWorkspace).toBe(workspace);
        expect(vm.workspaceNameAction).toBe('rename');
        expect(vm.onCancelWorkspaceName).not.toHaveBeenCalled();
        expect(vm.createNotificationError).toHaveBeenCalled();
        expect(vm.isWorkspaceTransitioning).toBe(false);
    });

    it('deletes the selected inactive workspace without touching unsaved layouts in the current workspace', async () => {
        const activeWorkspace = { id: 'current' };
        const layouts = [{ id: 'dirty-layout', dirty: true }];
        const vm = {
            allowDelete: true,
            workspaceStore: { activeWorkspace, remove: jest.fn().mockResolvedValue(undefined), flush: jest.fn() },
            managedWorkspace: null,
            isDeleteWorkspaceModalOpen: false,
            isWorkspaceTransitioning: false,
            openLayouts: layouts,
            pendingWorkspaceAction: null,
            requestWorkspaceAction: methods.requestWorkspaceAction,
            executeWorkspaceAction: methods.executeWorkspaceAction,
            syncActiveLayoutState: jest.fn(),
            scheduleWorkspaceSetup: jest.fn(),
            resetWorkspaceEditor: jest.fn(),
            $router: { replace: jest.fn() },
            createNotificationError: jest.fn(),
        };

        methods.onWorkspaceDelete.call(vm, { id: 'other', name: 'Shared workspace' });
        expect(vm.isDeleteWorkspaceModalOpen).toBe(true);
        await methods.onWorkspaceDeleteConfirm.call(vm);

        expect(vm.workspaceStore.remove).toHaveBeenCalledWith('other');
        expect(vm.workspaceStore.activeWorkspace).toBe(activeWorkspace);
        expect(vm.openLayouts).toBe(layouts);
        expect(vm.syncActiveLayoutState).not.toHaveBeenCalled();
        expect(vm.scheduleWorkspaceSetup).not.toHaveBeenCalled();
        expect(vm.workspaceStore.flush).not.toHaveBeenCalled();
        expect(vm.resetWorkspaceEditor).not.toHaveBeenCalled();
        expect(vm.$router.replace).not.toHaveBeenCalled();
        expect(vm.isDeleteWorkspaceModalOpen).toBe(false);
        expect(vm.managedWorkspace).toBeNull();
        expect(vm.pendingWorkspaceAction).toBeNull();
    });

    it('still asks to save or discard dirty layouts before deleting the active workspace', async () => {
        const action = { type: 'delete', id: 'current' };
        const vm = {
            allowDelete: true,
            workspaceStore: { activeWorkspace: { id: 'current' } },
            mutationQueue: Promise.resolve(),
            openLayouts: [{ id: 'dirty-layout', dirty: true }],
            syncActiveLayoutState: jest.fn(),
            isLayoutDirty: () => true,
            executeWorkspaceAction: jest.fn(),
            pendingWorkspaceAction: null,
        };

        await methods.requestWorkspaceAction.call(vm, action);

        expect(vm.pendingWorkspaceAction).toEqual(action);
        expect(vm.executeWorkspaceAction).not.toHaveBeenCalled();
    });

    it('flushes and closes the active workspace after its deletion is confirmed', async () => {
        const vm = {
            workspaceStore: {
                activeWorkspace: { id: 'current' },
                flush: jest.fn().mockResolvedValue(true),
                remove: jest.fn().mockResolvedValue(undefined),
            },
            scheduleWorkspaceSetup: jest.fn(),
            resetWorkspaceEditor: jest.fn(),
            $router: { replace: jest.fn().mockResolvedValue(undefined) },
            createNotificationError: jest.fn(),
            managedWorkspace: { id: 'current' },
        };

        await methods.executeWorkspaceAction.call(vm, { type: 'delete', id: 'current' });

        expect(vm.workspaceStore.remove).toHaveBeenCalledWith('current');
        expect(vm.workspaceStore.flush.mock.invocationCallOrder[0]).toBeLessThan(
            vm.workspaceStore.remove.mock.invocationCallOrder[0],
        );
        expect(vm.resetWorkspaceEditor).toHaveBeenCalledTimes(1);
        expect(vm.$router.replace).toHaveBeenCalledWith({ name: 'sw.experience.studio.editor' });
        expect(vm.managedWorkspace).toBeNull();
    });

    /** @characterization */
    it('closes the open workspace, so the canvas lists the workspaces again', async () => {
        const vm = {
            workspaceStore: {
                activeWorkspace: { id: 'current' },
                flush: jest.fn().mockResolvedValue(true),
                activate: jest.fn(),
                remove: jest.fn(),
            },
            scheduleWorkspaceSetup: jest.fn(),
            resetWorkspaceEditor: jest.fn(),
            workspaceCanvasConfiguration: { frames: [{ id: 'frame' }] },
            $router: { replace: jest.fn().mockResolvedValue(undefined) },
            createNotificationError: jest.fn(),
            pendingWorkspaceAction: { type: 'close' },
            isWorkspaceTransitioning: false,
        };

        await methods.executeWorkspaceAction.call(vm, { type: 'close' });

        expect(vm.workspaceStore.activate).toHaveBeenCalledWith(null);
        expect(vm.workspaceStore.remove).not.toHaveBeenCalled();
        // The canvas setup is saved first, and the canvas is emptied only after it has no workspace to save to.
        expect(vm.workspaceStore.flush.mock.invocationCallOrder[0]).toBeLessThan(
            vm.workspaceStore.activate.mock.invocationCallOrder[0],
        );
        expect(vm.workspaceStore.activate.mock.invocationCallOrder[0]).toBeLessThan(
            vm.resetWorkspaceEditor.mock.invocationCallOrder[0],
        );
        expect(vm.workspaceCanvasConfiguration).toEqual({
            frames: [],
            previewSalesChannelId: null,
            canvas: { panX: 0, panY: 0, zoom: 1 },
        });
        expect(vm.$router.replace).toHaveBeenCalledWith({ name: 'sw.experience.studio.editor' });
        expect(vm.pendingWorkspaceAction).toBeNull();
        expect(vm.isWorkspaceTransitioning).toBe(false);
        expect(vm.createNotificationError).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('keeps the workspace open when its canvas setup cannot be saved before it closes', async () => {
        const vm = {
            workspaceStore: {
                activeWorkspace: { id: 'current' },
                flush: jest.fn().mockResolvedValue(false),
                activate: jest.fn(),
            },
            scheduleWorkspaceSetup: jest.fn(),
            resetWorkspaceEditor: jest.fn(),
            $router: { replace: jest.fn() },
        };

        await methods.executeWorkspaceAction.call(vm, { type: 'close' });

        expect(vm.workspaceStore.activate).not.toHaveBeenCalled();
        expect(vm.resetWorkspaceEditor).not.toHaveBeenCalled();
        expect(vm.$router.replace).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('asks to save or discard dirty layouts before closing the workspace', async () => {
        const action = { type: 'close' };
        const vm = {
            workspaceStore: { activeWorkspace: { id: 'current' } },
            mutationQueue: Promise.resolve(),
            openLayouts: [{ id: 'dirty-layout' }],
            syncActiveLayoutState: jest.fn(),
            isLayoutDirty: () => true,
            executeWorkspaceAction: jest.fn(),
            pendingWorkspaceAction: null,
        };

        await methods.requestWorkspaceAction.call(vm, action);

        expect(vm.pendingWorkspaceAction).toEqual(action);
        expect(vm.executeWorkspaceAction).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('leaves the open workspace to show all workspaces, and has nothing to leave without one', () => {
        const vm = {
            workspaceStore: { activeWorkspace: { id: 'current' } as { id: string } | null },
            requestWorkspaceAction: jest.fn(),
        };

        methods.onWorkspaceBrowse.call(vm);
        expect(vm.requestWorkspaceAction).toHaveBeenCalledWith({ type: 'close' });

        vm.requestWorkspaceAction.mockClear();
        vm.workspaceStore.activeWorkspace = null;
        methods.onWorkspaceBrowse.call(vm);
        expect(vm.requestWorkspaceAction).not.toHaveBeenCalled();
    });

    it('keeps the canvas when deleting another workspace fails', async () => {
        const activeWorkspace = { id: 'current' };
        const vm = {
            workspaceStore: { activeWorkspace, remove: jest.fn().mockRejectedValue(new Error('Delete failed')) },
            resetWorkspaceEditor: jest.fn(),
            createNotificationError: jest.fn(),
            $t: (key: string) => key,
        };

        await methods.executeWorkspaceAction.call(vm, { type: 'delete', id: 'other' });

        expect(vm.workspaceStore.activeWorkspace).toBe(activeWorkspace);
        expect(vm.resetWorkspaceEditor).not.toHaveBeenCalled();
        expect(vm.createNotificationError).toHaveBeenCalled();
    });

    it.each([
        'onCancelWorkspaceName',
        'onCancelWorkspaceDelete',
        'cancelWorkspaceAction',
    ])('forgets the chosen workspace when a management action is canceled with %s', (method) => {
        const vm = {
            workspaceStore: { activeWorkspace: { id: 'current' } },
            managedWorkspace: { id: 'other' },
            workspaceNameAction: 'rename',
            pendingWorkspaceAction: { type: 'delete', id: 'current' },
        };

        methods[method].call(vm);

        expect(vm.managedWorkspace).toBeNull();
    });
});
