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

/**
 * The merchant gets back to the item that the merchant last had open in the single editor, see rule R9 of
 * specs/content/experience-studio/layout-single-editor.md.
 * @behavior
 * @see specs/content/experience-studio/layout-single-editor.md
 * @seeException The decision is the agreed spec ES-SINGLE-EDITOR, which no GitHub thread holds.
 */
describe('src/module/sw-experience-studio/store/experience-studio-shell.store: the last item of the single editor', () => {
    const store = getExperienceStudioShellStore();

    beforeEach(() => {
        store.$reset();
    });

    /** @behavior */
    it('remembers no item at first, and then the latest item', () => {
        expect(store.singleEditorLayoutId).toBeNull();

        store.rememberSingleEditorLayout('summer-sale');
        store.rememberSingleEditorLayout('inspiration');

        expect(store.singleEditorLayoutId).toBe('inspiration');
    });

    /** @behavior */
    it('forgets a deleted item only when it is the remembered one', () => {
        store.rememberSingleEditorLayout('summer-sale');

        store.forgetSingleEditorLayout('old-campaign');
        expect(store.singleEditorLayoutId).toBe('summer-sale');

        store.forgetSingleEditorLayout('summer-sale');
        expect(store.singleEditorLayoutId).toBeNull();
    });
});
