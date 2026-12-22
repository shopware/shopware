import { reactive, watch } from 'vue';
import type { NavigationGuardNext, RouteLocationNormalized } from 'vue-router';
import detailComponent from './index';

type LeaveGuard = (to: RouteLocationNormalized, from: RouteLocationNormalized, next: NavigationGuardNext) => void;

const component = detailComponent as unknown as {
    beforeRouteLeave: LeaveGuard;
    methods: Record<string, (...args: unknown[]) => unknown>;
};
const methods = component.methods;

const overview = {
    name: 'sw.experience.studio.index',
    fullPath: '/sw/experience/studio/index?view=pages',
} as unknown as RouteLocationNormalized;
const editorRoute = { name: 'sw.experience.studio.editor', fullPath: '/sw/experience/studio/editor' };
const workspaceRoute = {
    name: 'sw.experience.studio.workspace',
    fullPath: '/sw/experience/studio/workspace/current',
} as unknown as RouteLocationNormalized;

function createEditor(dirty: boolean) {
    const editor = reactive({
        isLeaveConfirmed: false,
        editorRouteNames: [
            'sw.experience.studio.editor',
            'sw.experience.studio.workspace',
        ],
        isWorkspaceTransitioning: false,
        isSavingAll: false,
        pendingWorkspaceAction: null as unknown,
        mutationQueue: Promise.resolve(),
        openLayouts: [
            { id: 'clean', dirty: false, isSaving: false },
            { id: 'edited', dirty, isSaving: false },
        ],
        syncActiveLayoutState: jest.fn(),
        isLayoutDirty: (layout: { dirty: boolean }) => layout.dirty,
        saveAllOpenLayouts: jest.fn().mockResolvedValue(true),
        scheduleWorkspaceSetup: jest.fn().mockResolvedValue(undefined),
        workspaceStore: { flush: jest.fn().mockResolvedValue(true) },
        executeWorkspaceAction: jest.fn(),
        mayLeaveEditor: methods.mayLeaveEditor,
        waitForRunningSaves: methods.waitForRunningSaves,
        leaveEditor: methods.leaveEditor,
        $watch: (source: () => boolean, callback: (value: boolean) => void) => watch(source, callback),
        $router: {
            // Runs the leave guard of the page, like the router does.
            push: jest.fn(
                (fullPath: string) =>
                    new Promise<unknown>((resolve) => {
                        leave(editor, { name: 'sw.experience.studio.index', fullPath }).then(resolve, resolve);
                    }),
            ),
        },
    });

    return editor;
}

function leave(editor: ReturnType<typeof createEditor>, to: object): Promise<unknown> {
    return new Promise((resolve) => {
        component.beforeRouteLeave.call(
            editor,
            to as RouteLocationNormalized,
            editorRoute as unknown as RouteLocationNormalized,
            resolve as NavigationGuardNext,
        );
    });
}

/** @sw-package discovery */
describe('Experience Studio editor leave', () => {
    /**
     * The editor asks like a switch of the workspace does, so a click on the Overview in the main toolbar does not
     * lose the unsaved changes of the open layouts.
     * @characterization
     */
    it('asks to save or discard the unsaved layout changes before the editor closes', async () => {
        const editor = createEditor(true);

        expect(await leave(editor, overview)).toBe(false);

        expect(editor.pendingWorkspaceAction).toEqual({ type: 'leave', to: overview.fullPath });
        expect(editor.syncActiveLayoutState).toHaveBeenCalled();
        expect(editor.workspaceStore.flush).not.toHaveBeenCalled();
    });

    /** @characterization */
    it.each([
        ['saves the layouts', true],
        ['discards the changes', false],
    ])('goes to the target when the merchant %s', async (_answer, save) => {
        const editor = createEditor(true);
        await leave(editor, overview);

        await methods.confirmWorkspaceAction.call(editor, save);

        expect(editor.saveAllOpenLayouts).toHaveBeenCalledTimes(save ? 1 : 0);
        expect(editor.$router.push).toHaveBeenCalledWith(overview.fullPath);
        expect(await editor.$router.push.mock.results[0].value).toBeUndefined();
        expect(editor.workspaceStore.flush).toHaveBeenCalledTimes(1);
        expect(editor.executeWorkspaceAction).not.toHaveBeenCalled();
        expect(editor.isLeaveConfirmed).toBe(false);
        expect(editor.isWorkspaceTransitioning).toBe(false);
    });

    /** @characterization */
    it('stays in the editor with the question when a layout cannot be saved', async () => {
        const editor = createEditor(true);
        await leave(editor, overview);
        editor.saveAllOpenLayouts.mockResolvedValue(false);

        await methods.confirmWorkspaceAction.call(editor, true);

        expect(editor.$router.push).not.toHaveBeenCalled();
        expect(editor.pendingWorkspaceAction).toEqual({ type: 'leave', to: overview.fullPath });
    });

    /**
     * @characterization
     */
    it('saves the canvas setup and closes the editor without a question when no layout has unsaved changes', async () => {
        const editor = createEditor(false);

        expect(await leave(editor, overview)).toBeUndefined();

        expect(editor.pendingWorkspaceAction).toBeNull();
        expect(editor.workspaceStore.flush).toHaveBeenCalledTimes(1);
    });

    /**
     * The editor, a workspace and a layout are routes of the same page, which keeps its open layouts between them.
     * @characterization
     */
    it('asks nothing when the merchant changes between the routes of the editor', async () => {
        const editor = createEditor(true);

        expect(await leave(editor, workspaceRoute)).toBeUndefined();

        expect(editor.pendingWorkspaceAction).toBeNull();
        expect(editor.syncActiveLayoutState).not.toHaveBeenCalled();
        expect(editor.workspaceStore.flush).toHaveBeenCalledTimes(1);
    });

    /**
     * @characterization
     */
    it('stays in the editor when the canvas setup cannot be saved', async () => {
        const editor = createEditor(false);
        editor.workspaceStore.flush.mockResolvedValue(false);

        expect(await leave(editor, overview)).toBe(false);
    });

    /**
     * A logout, or the end of the session, opens the login. The session is over, so the editor neither asks nor saves.
     * @characterization
     */
    it.each([
        'sw.login.index.login',
        'sw.inactivity.login.index',
    ])('goes to the login route %s without a question', async (name) => {
        const editor = createEditor(true);

        expect(await leave(editor, { name, fullPath: '/login' })).toBeUndefined();

        expect(editor.pendingWorkspaceAction).toBeNull();
        expect(editor.workspaceStore.flush).not.toHaveBeenCalled();
    });

    /**
     * A click on Save right before the leave stores the changes, so the editor asks nothing about them.
     * @characterization
     */
    it('waits for a running save before it asks about unsaved changes', async () => {
        const editor = createEditor(true);
        editor.isSavingAll = true;
        editor.openLayouts[1].isSaving = true;

        const leaving = leave(editor, overview);
        await flushPromises();

        expect(editor.syncActiveLayoutState).not.toHaveBeenCalled();

        editor.openLayouts[1].dirty = false;
        editor.openLayouts[1].isSaving = false;
        editor.isSavingAll = false;

        expect(await leaving).toBeUndefined();
        expect(editor.pendingWorkspaceAction).toBeNull();
    });
});
