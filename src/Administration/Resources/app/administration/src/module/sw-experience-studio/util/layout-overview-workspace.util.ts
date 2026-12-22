import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewItemWorkspace,
    ContentSystemLayoutOverviewWorkspaceChange,
} from 'src/core/service/api/content-system-layout-overview.api.service';

/**
 * What the workspace does to the item; `null` when the item is not in the workspace or the server does not know it.
 *
 * @private
 * @sw-package discovery
 */
export function getWorkspaceChange(
    item: ContentSystemLayoutOverviewItem,
    workspaceId: string,
): ContentSystemLayoutOverviewWorkspaceChange | null {
    return item.workspaces.find((workspace) => workspace.id === workspaceId)?.change ?? null;
}

/**
 * The workspaces an item has a workspace note for: each workspace that changed the item or created it. A workspace
 * without changes of the item gets no note, and neither does the workspace whose list shows the item.
 *
 * @private
 * @sw-package discovery
 */
export function getWorkspaceNotes(
    item: ContentSystemLayoutOverviewItem,
    activeWorkspaceId: string | null = null,
): ContentSystemLayoutOverviewItemWorkspace[] {
    return item.workspaces.filter((workspace) => {
        return workspace.id !== activeWorkspaceId && (workspace.change === 'changed' || workspace.change === 'new');
    });
}

/**
 * The names the workspace column of the table shows for an item.
 *
 * @private
 * @sw-package discovery
 */
export function getWorkspaceNames(item: ContentSystemLayoutOverviewItem): string[] {
    return item.workspaces.map((workspace) => workspace.name);
}
