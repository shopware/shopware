import '../../../store/experience-studio-workspace.store';
import type { ExperienceStudioWorkspaceStore } from '../../../store/experience-studio-workspace.store';
import type { ContentWorkspace } from '../../../types/workspace.types';
import { createWorkspaceConfiguration } from '../../../util/workspace-configuration.util';

/**
 * Opens a workspace in the store, because the canvas edits layouts only in a workspace. Without one, its sidebar lists
 * the workspaces instead of the layouts. The arrangement of the canvas is not saved, so a test needs no repository of
 * workspaces. `closeTestWorkspace` leaves the workspace after the test.
 *
 * @private
 * @sw-package discovery
 */
export function openTestWorkspace(): ExperienceStudioWorkspaceStore {
    const store = Shopware.Store.get('experienceStudioWorkspace' as never) as ExperienceStudioWorkspaceStore;

    store.activate({
        id: 'workspace',
        name: 'Workspace',
        configuration: createWorkspaceConfiguration(),
    } as ContentWorkspace);
    jest.spyOn(store, 'schedule').mockImplementation(() => {});

    return store;
}

/** @private @sw-package discovery */
export function closeTestWorkspace(): void {
    (Shopware.Store.get('experienceStudioWorkspace' as never) as ExperienceStudioWorkspaceStore).$reset();
}
