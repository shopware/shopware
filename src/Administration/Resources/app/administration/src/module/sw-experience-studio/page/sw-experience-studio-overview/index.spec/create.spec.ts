import type { LocationQuery } from 'vue-router';
import { mountOverview, OVERVIEW_ITEMS } from './overview-page.fixtures';

const LEGAL_ID = 'a'.repeat(32);

/** Mounts the Overview in the view, whose create dialog names the kind and emits what it can emit. */
function mountToCreate(
    view: string | null,
    privileges = ['experience_studio.creator'],
    query: LocationQuery = view === null ? {} : { view },
) {
    return mountOverview({
        items: [OVERVIEW_ITEMS.summerSale],
        labels: [{ id: LEGAL_ID, name: 'Legal', color: 'grey', itemCount: 0 }],
        query,
        privileges,
        stubs: {
            'sw-experience-studio-overview-create-modal': {
                props: ['kind'],
                emits: ['created', 'close'],
                template:
                    '<div class="create-modal" :data-kind="String(kind)"><button class="created" @click="$emit(\'created\', \'new-layout\')"></button><button class="close" @click="$emit(\'close\')"></button></div>',
            },
        },
    });
}

/**
 * The create action of the Overview, see rule R2 of specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview create', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    const createButton = '.sw-experience-studio-overview-header__create';

    /** @behavior */
    it.each([
        ['landing_page', 'landing_page'],
        ['product', 'product'],
        ['category', 'category'],
        [null, 'null'],
    ])('creates an item of the kind of the view %s', async (view, kind) => {
        const { wrapper } = await mountToCreate(view);

        expect(wrapper.find('.create-modal').exists()).toBe(false);

        await wrapper.get(createButton).trigger('click');

        expect(wrapper.get('.create-modal').attributes('data-kind')).toBe(kind);
    });

    /** @behavior */
    it('opens the new item in the editor', async () => {
        const { wrapper, router } = await mountToCreate('landing_page');

        await wrapper.get(createButton).trigger('click');
        await wrapper.get('.create-modal .created').trigger('click');

        expect(wrapper.find('.create-modal').exists()).toBe(false);
        expect(router.push).toHaveBeenLastCalledWith({ name: 'sw.experience.studio.detail', params: { id: 'new-layout' } });
    });

    /** @behavior */
    it('lets the create dialog ask for the kind in All, and opens the new item in the editor', async () => {
        const { wrapper, router } = await mountToCreate(null);

        await wrapper.get(createButton).trigger('click');

        expect(wrapper.get('.create-modal').attributes('data-kind')).toBe('null');

        await wrapper.get('.create-modal .created').trigger('click');

        expect(wrapper.find('.create-modal').exists()).toBe(false);
        expect(router.push).toHaveBeenLastCalledWith({ name: 'sw.experience.studio.detail', params: { id: 'new-layout' } });
    });

    /** @behavior */
    it('lets the create dialog ask for the kind in the list of a label, and opens the new item in the editor', async () => {
        const { wrapper, router } = await mountToCreate(null, undefined, { label: LEGAL_ID });

        await wrapper.get(createButton).trigger('click');

        // The modal sends no label, see its own spec, so the new item is not in the view of the label.
        expect(wrapper.get('.create-modal').attributes('data-kind')).toBe('null');

        await wrapper.get('.create-modal .created').trigger('click');

        expect(router.push).toHaveBeenLastCalledWith({ name: 'sw.experience.studio.detail', params: { id: 'new-layout' } });
    });

    /** @behavior */
    it('creates nothing when the merchant cancels', async () => {
        const { wrapper, router } = await mountToCreate('landing_page');

        await wrapper.get(createButton).trigger('click');
        await wrapper.get('.create-modal .close').trigger('click');

        expect(wrapper.find('.create-modal').exists()).toBe(false);
        expect(router.push).not.toHaveBeenCalled();
    });

    /** @behavior */
    it('shows no create action without the creator role', async () => {
        const { wrapper } = await mountToCreate(null, ['experience_studio.viewer']);

        expect(wrapper.find(createButton).exists()).toBe(false);
    });
});
