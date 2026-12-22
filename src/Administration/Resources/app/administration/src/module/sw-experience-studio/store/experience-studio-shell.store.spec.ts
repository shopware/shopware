/**
 * @sw-package discovery
 */
import { getExperienceStudioShellStore } from './experience-studio-shell.store';

/**
 * When the merchant leaves the editor, the Overview is the same as before, see rule R10 of
 * specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('src/module/sw-experience-studio/store/experience-studio-shell.store', () => {
    const store = getExperienceStudioShellStore();

    beforeEach(() => {
        store.$reset();
    });

    /** @behavior */
    it('remembers no state of the Overview at first', () => {
        expect(Shopware.Store.get('experienceStudioShell')).toBe(store);
        expect(store.overviewQuery).toStrictEqual({});
    });

    /** @behavior */
    it('remembers the state of the Overview when the merchant leaves it', () => {
        const query = { view: 'templates', term: 'winter', sortBy: 'name', selected: 'layout-1' };

        store.rememberOverviewQuery(query);
        query.term = 'summer';

        expect(store.overviewQuery).toStrictEqual({
            view: 'templates',
            term: 'winter',
            sortBy: 'name',
            selected: 'layout-1',
        });
    });

    /** @behavior */
    it('remembers only the latest state of the Overview', () => {
        store.rememberOverviewQuery({ view: 'templates', term: 'winter' });
        store.rememberOverviewQuery({ view: 'pages' });

        expect(store.overviewQuery).toStrictEqual({ view: 'pages' });
    });
});
