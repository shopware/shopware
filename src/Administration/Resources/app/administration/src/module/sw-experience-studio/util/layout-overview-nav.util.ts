/**
 * A group of the left panel of the Overview that the user can fold away.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutOverviewNavGroup = 'savedViews' | 'workspaces' | 'labels';

/**
 * The browser keeps which groups a user folded, for each user on their own, because several users can share a browser.
 */
function storageKey(group: LayoutOverviewNavGroup): string | null {
    const userId = Shopware.Store.get('session').currentUser?.id;

    return userId ? `sw-experience-studio.overview.folded.${group}.${userId}` : null;
}

/**
 * Whether the current user folded the group away. Without a known user, or when the browser does not offer the
 * storage, each group is open.
 *
 * @private
 * @sw-package discovery
 */
export function isLayoutOverviewNavGroupFolded(group: LayoutOverviewNavGroup): boolean {
    const key = storageKey(group);

    if (key === null) {
        return false;
    }

    try {
        return localStorage.getItem(key) === 'true';
    } catch {
        return false;
    }
}

/**
 * Remembers whether the current user folded the group away. Without a known user, or when the browser does not offer
 * the storage, the group stays as it is only until the page is left.
 *
 * @private
 * @sw-package discovery
 */
export function rememberLayoutOverviewNavGroupFolded(group: LayoutOverviewNavGroup, folded: boolean): void {
    const key = storageKey(group);

    if (key === null) {
        return;
    }

    try {
        if (folded) {
            localStorage.setItem(key, 'true');
        } else {
            localStorage.removeItem(key);
        }
    } catch {
        // The browser does not offer the storage, for example in a private window.
    }
}
