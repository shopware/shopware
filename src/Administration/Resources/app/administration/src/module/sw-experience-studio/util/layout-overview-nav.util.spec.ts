/**
 * @sw-package discovery
 */
import { isLayoutOverviewNavGroupFolded, rememberLayoutOverviewNavGroupFolded } from './layout-overview-nav.util';

function signIn(userId: string | null): void {
    Shopware.Store.get('session').currentUser = userId ? ({ id: userId } as Entity<'user'>) : null;
}

/**
 * Which groups of the left panel of the Overview a user folded away.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the Experience Studio design prototype in shopware/ux-prototypes, which the issue links.
 */
describe('module/sw-experience-studio/util/layout-overview-nav.util', () => {
    beforeEach(() => {
        localStorage.clear();
        signIn('user-anna');
    });

    afterEach(() => {
        jest.restoreAllMocks();
        signIn(null);
    });

    /** @behavior */
    it('remembers in the browser which groups the user folded away', () => {
        expect(isLayoutOverviewNavGroupFolded('workspaces')).toBe(false);

        rememberLayoutOverviewNavGroupFolded('workspaces', true);

        expect(isLayoutOverviewNavGroupFolded('workspaces')).toBe(true);
        expect(isLayoutOverviewNavGroupFolded('labels')).toBe(false);
        expect(localStorage.getItem('sw-experience-studio.overview.folded.workspaces.user-anna')).toBe('true');

        rememberLayoutOverviewNavGroupFolded('workspaces', false);

        expect(isLayoutOverviewNavGroupFolded('workspaces')).toBe(false);
        expect(localStorage).toHaveLength(0);
    });

    /** @behavior */
    it('keeps the groups of each user on their own in a shared browser', () => {
        rememberLayoutOverviewNavGroupFolded('labels', true);
        signIn('user-ben');

        expect(isLayoutOverviewNavGroupFolded('labels')).toBe(false);

        signIn('user-anna');

        expect(isLayoutOverviewNavGroupFolded('labels')).toBe(true);
    });

    /** @behavior */
    it('opens each group and remembers nothing while the user is not known', () => {
        localStorage.setItem('sw-experience-studio.overview.folded.labels.null', 'true');
        signIn(null);

        rememberLayoutOverviewNavGroupFolded('workspaces', true);

        expect(isLayoutOverviewNavGroupFolded('workspaces')).toBe(false);
        expect(isLayoutOverviewNavGroupFolded('labels')).toBe(false);
        expect(localStorage).toHaveLength(1);
    });

    /** @behavior */
    it('opens each group when the browser does not offer the storage', () => {
        jest.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new DOMException('The storage is not available.', 'SecurityError');
        });
        jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new DOMException('The quota is exceeded.', 'QuotaExceededError');
        });

        expect(() => rememberLayoutOverviewNavGroupFolded('workspaces', true)).not.toThrow();
        expect(isLayoutOverviewNavGroupFolded('workspaces')).toBe(false);
    });
});
