import type { LocationQuery } from 'vue-router';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import 'src/module/sw-experience-studio/store/experience-studio-workspace.store';
import type { ExperienceStudioWorkspaceStore } from 'src/module/sw-experience-studio/store/experience-studio-workspace.store';
import { DISPLAY_MODE_KEY, mountOverview, overviewItem } from './overview-page.fixtures';

const SPRING_ID = 'a'.repeat(32);
const HERO_ID = 'b'.repeat(32);

const spring: ContentSystemLayoutOverviewWorkspace = {
    id: SPRING_ID,
    name: 'Spring collection 2027',
    itemCount: 2,
    createdAt: '2026-11-20T09:00:00.000+00:00',
    createdBy: { id: 'tobias', name: 'Tobias Keller', avatarUrl: 'https://shop.example/media/tobias.jpg' },
};
const heroIdeas: ContentSystemLayoutOverviewWorkspace = { ...spring, id: HERO_ID, name: 'Hero ideas', itemCount: 0 };

const inSpring = [{ id: SPRING_ID, name: 'Spring collection 2027', change: null }];
const colourFamily = overviewItem({ name: 'Colour family', kind: 'category', workspaces: inSpring });
const inspiration = overviewItem({ name: 'Inspiration', workspaces: inSpring });
const shipping = overviewItem({ name: 'Shipping' });

function workspaceStore(): ExperienceStudioWorkspaceStore {
    return Shopware.Store.get('experienceStudioWorkspace');
}

/** Mounts the Overview with the list of the workspaces and the filter menu, and adds the rows of the workspaces. */
async function mountWithWorkspaces(
    workspaces: ContentSystemLayoutOverviewWorkspace[],
    query: LocationQuery = {},
    displayMode = 'grid',
    privileges?: string[],
) {
    const view = await mountOverview({
        items: [
            colourFamily,
            inspiration,
            shipping,
        ],
        workspaces,
        query,
        userConfig: { [DISPLAY_MODE_KEY]: [displayMode] },
        privileges,
        parts: [
            'sw-experience-studio-overview-workspace-list',
            'sw-experience-studio-overview-filter-menu',
        ],
        stubs: {
            // Emits the workspace that the merchant renamed, or the new one.
            'sw-experience-studio-overview-workspace-modal': {
                props: ['workspace'],
                emits: [
                    'created',
                    'renamed',
                ],
                template: `<button class="workspace-modal-stub" @click="workspace ? $emit('renamed', workspace.id) : $emit('created', '${HERO_ID}')"></button>`,
            },
            'mt-avatar': {
                props: ['firstName', 'lastName', 'imageUrl'],
                template: '<span class="avatar-stub" :data-image="imageUrl">{{ firstName }}|{{ lastName }}</span>',
            },
        },
    });

    return {
        ...view,
        workspaceRows: () =>
            view.wrapper
                .findAll('.sw-experience-studio-overview-workspace-list .sw-experience-studio-overview-nav-group__row')
                .map((row) => row.text()),
    };
}

describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (workspaces)', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lists the workspaces below the views with the number of their items', async () => {
        const view = await mountWithWorkspaces([
            spring,
            heroIdeas,
        ]);

        expect(view.workspaceRows()).toEqual([
            'Spring collection 2027 2',
            'Hero ideas 0',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('has no workspace list, filter or column while no workspace exists, but offers to create one', async () => {
        const view = await mountWithWorkspaces([], {}, 'table');

        expect(
            view.wrapper
                .find('.sw-experience-studio-overview-workspace-list .sw-experience-studio-overview-nav-group__row')
                .exists(),
        ).toBe(false);
        expect(
            view.wrapper
                .find('.sw-experience-studio-overview-workspace-list .sw-experience-studio-overview-nav-group__create')
                .exists(),
        ).toBe(true);
        expect(view.wrapper.find('[data-filter="inWorkspace"]').exists()).toBe(false);
        expect(view.wrapper.find('[data-column-option="workspaces"]').exists()).toBe(false);
    });

    /**
     * The page sends the selected workspace and shows the items of the answer. The PHP tests of the listing verify
     * which items a workspace lists.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the items of the selected workspace and marks no view as current', async () => {
        const view = await mountWithWorkspaces([spring]);

        await view.click(`.sw-experience-studio-overview-workspace-list [data-nav-item="${SPRING_ID}"]`);

        expect(view.route.query).toEqual({ workspace: SPRING_ID });
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ workspaceId: SPRING_ID }),
        );
        expect(view.listedNames()).toEqual([
            'Colour family',
            'Inspiration',
        ]);
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain(
            'Spring collection 2027',
        );
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain('(2)');
        expect(view.wrapper.find('.sw-experience-studio-overview-nav__views .is--active').exists()).toBe(false);
        expect(
            view.wrapper
                .get(`.sw-experience-studio-overview-workspace-list [data-nav-item="${SPRING_ID}"]`)
                .attributes('aria-current'),
        ).toBe('page');
        expect(view.wrapper.find('.sw-experience-studio-overview-header__create').exists()).toBe(false);
        expect(view.wrapper.get('.sw-experience-studio-overview-header__creator').text()).toBe(
            'sw-experience-studio.overview.workspace.createdBy',
        );
        expect(view.wrapper.get('.sw-experience-studio-overview-header__subline .avatar-stub').text()).toBe('Tobias|Keller');
        expect(view.wrapper.get('.avatar-stub').attributes('data-image')).toBe('https://shop.example/media/tobias.jpg');

        await view.click('.sw-experience-studio-overview-header__open-workspace');

        expect(view.router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.workspace',
            params: { workspaceId: SPRING_ID },
        });
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('creates an empty workspace from the sidebar and shows its list without opening the editor', async () => {
        const view = await mountWithWorkspaces([
            spring,
            heroIdeas,
        ]);

        expect(view.wrapper.find('.workspace-modal-stub').exists()).toBe(false);

        await view.click('.sw-experience-studio-overview-workspace-list .sw-experience-studio-overview-nav-group__create');
        await view.click('.workspace-modal-stub');

        expect(view.route.query).toEqual({ workspace: HERO_ID });
        expect(view.router.push).not.toHaveBeenCalledWith(
            expect.objectContaining({ name: 'sw.experience.studio.workspace' }),
        );
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain('Hero ideas');
        expect(view.wrapper.find('.workspace-modal-stub').exists()).toBe(false);
    });

    /**
     * The list of the new workspace opened over the editor when the merchant went there while the Overview still
     * loaded the items.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('stays in the editor when the merchant opened it while the Overview loaded a new workspace', async () => {
        const view = await mountWithWorkspaces([
            spring,
            heroIdeas,
        ]);
        const answer = view.overviewService.getOverview.getMockImplementation()!;
        let arrive = (): void => undefined;

        view.overviewService.getOverview.mockImplementationOnce((request) => {
            return new Promise((resolve) => {
                arrive = () => resolve(answer(request));
            });
        });

        await view.click('.sw-experience-studio-overview-workspace-list .sw-experience-studio-overview-nav-group__create');
        await view.click('.workspace-modal-stub');
        view.route.name = 'sw.experience.studio.detail';
        view.route.query = {};
        await flushPromises();
        view.router.push.mockClear();

        arrive();
        await flushPromises();

        expect(view.router.push).not.toHaveBeenCalled();
        expect(view.route.name).toBe('sw.experience.studio.detail');
    });

    /**
     * A failed request emptied the list of workspaces, so the list of a workspace lost its name.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('keeps the workspaces when the list cannot be loaded', async () => {
        const view = await mountWithWorkspaces([spring], { workspace: SPRING_ID });

        view.overviewService.getOverview.mockRejectedValueOnce(new Error('failed'));
        await view.click('[data-filter="kinds-product"]');

        expect(view.wrapper.find('.sw-experience-studio-overview__error').exists()).toBe(true);
        expect(view.workspaceRows()).toEqual(['Spring collection 2027 2']);
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain(
            'Spring collection 2027',
        );
        expect(view.wrapper.find('.sw-experience-studio-overview-header__create').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows no workspace section to a viewer while no workspace exists', async () => {
        const view = await mountWithWorkspaces([], {}, 'table', ['experience_studio.viewer']);

        expect(view.wrapper.find('.sw-experience-studio-overview-workspace-list').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers no create, rename or delete action for workspaces to a viewer', async () => {
        const view = await mountWithWorkspaces([spring], {}, 'grid', ['experience_studio.viewer']);

        expect(view.wrapper.find('.sw-experience-studio-overview-workspace-list').exists()).toBe(true);
        expect(
            view.wrapper
                .find('.sw-experience-studio-overview-workspace-list .sw-experience-studio-overview-nav-group__create')
                .exists(),
        ).toBe(false);
        expect(
            view.wrapper
                .find('.sw-experience-studio-overview-workspace-list .sw-experience-studio-overview-nav-group__menu')
                .exists(),
        ).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers the rename of a workspace to an editor and its delete only to a deleter', async () => {
        const getActions = async (privileges: string[]) => {
            const view = await mountWithWorkspaces([spring], {}, 'grid', privileges);

            return view.wrapper
                .findAll('[data-workspace-action]')
                .map((action) => action.attributes('data-workspace-action'));
        };

        expect(await getActions(['experience_studio.editor'])).toEqual(['rename']);
        expect(await getActions(['experience_studio.deleter'])).toEqual(['delete']);
        expect(
            await getActions([
                'experience_studio.editor',
                'experience_studio.deleter',
            ]),
        ).toEqual([
            'rename',
            'delete',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lists the new name after the merchant renamed a workspace', async () => {
        const workspaces = [
            heroIdeas,
            spring,
        ];
        const view = await mountWithWorkspaces(workspaces);

        await view.click('[data-workspace-action="rename"]');
        workspaces[0] = { ...heroIdeas, name: 'Hero ideas 2027' };
        await view.click('.workspace-modal-stub');

        expect(view.workspaceRows()).toEqual([
            'Hero ideas 2027 0',
            'Spring collection 2027 2',
        ]);
        expect(view.wrapper.find('.workspace-modal-stub').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows all items after the merchant deleted the workspace whose list the Overview shows', async () => {
        const workspaces = [
            spring,
            heroIdeas,
        ];
        const remove = jest.spyOn(workspaceStore(), 'remove').mockImplementation((id) => {
            workspaces.splice(
                workspaces.findIndex((workspace) => workspace.id === id),
                1,
            );

            return Promise.resolve();
        });
        const view = await mountWithWorkspaces(workspaces, { workspace: SPRING_ID });

        expect(view.listedNames()).toEqual([
            'Colour family',
            'Inspiration',
        ]);

        await view.click('[data-workspace-action="delete"]');
        await view.click('.sw-experience-studio-overview-confirm-delete-modal__confirm');

        expect(remove).toHaveBeenCalledWith(SPRING_ID);
        expect(view.route.query).toEqual({});
        expect(view.listedNames()).toEqual([
            'Colour family',
            'Inspiration',
            'Shipping',
        ]);
        expect(view.workspaceRows()).toEqual(['Hero ideas 0']);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('returns from the list of a workspace to All', async () => {
        const view = await mountWithWorkspaces([spring], { workspace: SPRING_ID });

        await view.click('.sw-experience-studio-overview-nav__views [data-nav-item="all"]');

        expect(view.route.query).toEqual({});
        expect(view.listedNames()).toHaveLength(3);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('opens the canvas of the workspace from its list, and the item alone from All', async () => {
        const view = await mountWithWorkspaces([spring], { workspace: SPRING_ID });

        await view.wrapper.get('[data-item-id="inspiration"]').trigger('dblclick');

        expect(view.router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.workspace',
            params: { workspaceId: SPRING_ID },
        });

        const all = await mountWithWorkspaces([spring]);

        await all.wrapper.get('[data-item-id="inspiration"]').trigger('dblclick');

        expect(all.router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.detail',
            params: { id: 'inspiration' },
        });
    });

    /**
     * The Admin half of the example: the page sends the filter and shows the items of the answer. The PHP tests of
     * the listing verify which items are in a workspace.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('filters the items that are in a workspace @spec:ES-WORKSPACES-005', async () => {
        const view = await mountWithWorkspaces([spring]);

        await view.click('[data-filter="inWorkspace"]');

        expect(view.route.query).toEqual({ inWorkspace: '1' });
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ workspaceId: null, inWorkspace: true }),
        );
        expect(view.listedNames()).toEqual([
            'Colour family',
            'Inspiration',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the workspaces of each item in a column, until the merchant removes it @spec:ES-WORKSPACES-005', async () => {
        const view = await mountWithWorkspaces([spring], {}, 'table');

        const cells = view.wrapper.findAll('td[data-column="workspaces"]');

        expect(cells.map((cell) => cell.text()).slice(0, 2)).toEqual([
            'Spring collection 2027',
            'Spring collection 2027',
        ]);
        // "Shipping" is in no workspace: a screen reader reads a word instead of the dash.
        expect(cells[2].get('[aria-hidden="true"]').text()).toBe('sw-experience-studio.overview.emptyValue.sign');
        expect(cells[2].get('.visually-hidden').text()).toBe('sw-experience-studio.overview.emptyValue.text');

        await view.click('[data-column-option="workspaces"]');

        expect(view.wrapper.find('td[data-column="workspaces"]').exists()).toBe(false);
    });
});
