/**
 * @sw-package discovery
 */
import type { Extension } from 'src/app/store/extensions.store';
import { notifications, openLayoutEditor, storedLayout } from './fixtures';

const copilot: Extension = { name: 'SwagCopilot', baseUrl: '', permissions: {}, type: 'app' };
const changedByAnApp: unknown = expect.objectContaining({ title: 'global.entity-change.titleChangedByAnApp' });
const deletedByAnApp: unknown = expect.objectContaining({ title: 'global.entity-change.titleDeletedByAnApp' });

describe('module/sw-cms/page/sw-cms-detail/app-changes', () => {
    let serverText: string;

    function openLayout(options: { versionId?: string; inherited?: boolean } = {}) {
        serverText = 'Summer sale';

        return openLayoutEditor(() => Promise.resolve(storedLayout({ ...options, text: serverText })));
    }

    // Apps report a change to a section, block or element of a layout as a change to the layout.
    async function reportLayoutChange(operation: 'upsert' | 'delete') {
        Shopware.Service('entityChangeService').publish([{ entity: 'cms_page', ids: ['layout-id'], operation }], copilot);
        await flushPromises();
    }

    function shownLayout() {
        return Shopware.Store.get('cmsPage').currentPage!;
    }

    function shownText() {
        return Shopware.Utils.get(shownLayout(), 'sections[0].blocks[0].slots[0].config.content.value');
    }

    /** @characterization */
    it.each([
        ['the stored config of its element lacks default keys', {}],
        ['its element uses the config of the default language', { inherited: true }],
    ])('reloads the layout and shows the changed element when %s', async (_, options) => {
        await openLayout(options);

        serverText = 'Winter sale';
        await reportLayoutChange('upsert');

        expect(shownText()).toBe('Winter sale');
        expect(notifications()).toEqual([]);
    });

    /** @characterization */
    it.each([
        ['an element', () => Shopware.Store.get('cmsPage').updateElementConfig('slot-id', 'content.value', 'Autumn')],
        ['the layout name', () => Object.assign(shownLayout(), { name: 'Autumn' })],
        ['the blocks of a section', () => shownLayout().sections![0].blocks!.remove('block-id')],
        ['the sections', () => shownLayout().sections!.remove('section-id')],
    ])('keeps the merchant edits to %s and offers a reload instead', async (_, edit) => {
        await openLayout();
        edit();
        const editedLayout = shownLayout();

        serverText = 'Winter sale';
        await reportLayoutChange('upsert');

        expect(shownLayout()).toBe(editedLayout);
        expect(notifications()).toEqual([changedByAnApp]);
    });

    /** @characterization */
    it('reloads the layout when the merchant chooses Reload in the notification', async () => {
        await openLayout();
        Shopware.Store.get('cmsPage').updateElementConfig('slot-id', 'content.value', 'Autumn sale');
        serverText = 'Winter sale';
        await reportLayoutChange('upsert');

        notifications()[0].actions?.[0].method?.();
        await flushPromises();

        expect(shownText()).toBe('Winter sale');
    });

    /** @characterization */
    it('ignores changes while a draft version of the layout is open', async () => {
        const router = await openLayout({ versionId: 'draft-version-id' });

        serverText = 'Winter sale';
        await reportLayoutChange('upsert');
        await reportLayoutChange('delete');

        expect(shownText()).toBe('Summer sale');
        expect(router.currentRoute.value.name).toBe('sw.cms.detail');
        expect(notifications()).toEqual([]);
    });

    /** @characterization */
    it('returns to the layout listing with a notification when the layout was deleted', async () => {
        const router = await openLayout();

        await reportLayoutChange('delete');

        expect(router.currentRoute.value.name).toBe('sw.cms.index');
        expect(notifications()).toEqual([deletedByAnApp]);
    });

    /** @characterization */
    it('only reports the deletion when the layout was deleted during a reload', async () => {
        let finishReload: (layout: null) => void = () => {};
        const reload = new Promise<null>((resolve) => {
            finishReload = resolve;
        });
        const router = await openLayoutEditor(
            jest.fn<Promise<unknown>, []>().mockResolvedValueOnce(storedLayout()).mockReturnValueOnce(reload),
        );

        await reportLayoutChange('upsert');
        await reportLayoutChange('delete');
        finishReload(null);
        await flushPromises();

        expect(router.currentRoute.value.name).toBe('sw.cms.index');
        expect(notifications()).toEqual([deletedByAnApp]);
    });

    /** @characterization */
    it('reports a layout that a reload finds gone after a guard kept the editor open', async () => {
        const router = await openLayoutEditor(
            jest.fn<Promise<unknown>, []>().mockResolvedValueOnce(storedLayout()).mockResolvedValueOnce(null),
        );
        const removeGuard = router.beforeEach(() => false);
        await router.push({ name: 'sw.cms.index' });
        removeGuard();

        await reportLayoutChange('upsert');

        expect(router.currentRoute.value.name).toBe('sw.cms.index');
        expect(notifications()).toEqual([
            expect.objectContaining({ message: 'sw-cms.detail.notification.messageLayoutNotFound' }),
        ]);
    });
});
