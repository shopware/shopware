import { mount } from '@vue/test-utils';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewItemWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';

function item(name: string, workspaces: ContentSystemLayoutOverviewItemWorkspace[]): ContentSystemLayoutOverviewItem {
    return {
        id: name,
        name,
        kind: 'landing_page',
        status: 'unpublished_changes',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T10:00:00.000+00:00',
        usage: null,
        assignedCount: 1,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces,
        labelIds: [],
    };
}

function inWorkspace(
    name: string,
    change: ContentSystemLayoutOverviewItemWorkspace['change'],
): ContentSystemLayoutOverviewItemWorkspace {
    return { id: name, name, change };
}

const COMPONENT_NAME = 'sw-experience-studio-overview-workspace-note';

/**
 * The module registers the component with the next change to its index file. Until then the component has no entry
 * in the import map of `wrapTestComponent`, so the test registers it. It does so through `componentFactory`, because
 * the generator of that map reads each direct call of the register method in `src/`, also in a spec file.
 */
async function buildComponent() {
    const componentFactory = Shopware.Component;

    if (!componentFactory.getComponentRegistry().has(COMPONENT_NAME)) {
        componentFactory.register(
            COMPONENT_NAME,
            () => import('src/module/sw-experience-studio/component/sw-experience-studio-overview-workspace-note'),
        );
    }

    return await componentFactory.build(COMPONENT_NAME);
}

async function createWrapper(props: {
    item: ContentSystemLayoutOverviewItem;
    activeWorkspaceId?: string | null;
    variant?: 'card' | 'cell';
}) {
    const wrapper = mount(await buildComponent(), {
        props,
        global: {
            stubs: { 'mt-icon': true },
            mocks: { $t: (key: string, values?: { name?: string }) => `${key.split('.').pop()}: ${values?.name}` },
        },
    });

    const notes = () => wrapper.findAll('.sw-experience-studio-overview-workspace-note__note');

    return { wrapper, notes };
}

/**
 * The workspace notes of an item, see rule R3 of specs/content/experience-studio/layout-workspaces.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-workspace-note', () => {
    /** @behavior */
    it('names the workspace that has changes of the item', async () => {
        const { notes } = await createWrapper({ item: item('Shipping', [inWorkspace('Service pages', 'changed')]) });

        expect(notes().map((note) => note.text())).toEqual(['noteChanged: Service pages']);
    });

    /** @behavior */
    it('shows one note for each workspace that has changes of the item', async () => {
        const { notes } = await createWrapper({
            item: item('Community', [
                inWorkspace('Hero ideas', 'changed'),
                inWorkspace('Spring collection 2027', 'changed'),
            ]),
        });

        expect(notes().map((note) => note.text())).toEqual([
            'noteChanged: Hero ideas',
            'noteChanged: Spring collection 2027',
        ]);
    });

    /** @behavior */
    it('shows no note for a workspace without changes of the item', async () => {
        const { wrapper } = await createWrapper({
            item: item('Inspiration', [inWorkspace('Service pages', 'unchanged')]),
        });

        expect(wrapper.find('.sw-experience-studio-overview-workspace-note').exists()).toBe(false);
    });

    /** @behavior */
    it('tells that an item is new in its workspace', async () => {
        const { notes } = await createWrapper({
            item: item('Spring lookbook', [inWorkspace('Spring collection 2027', 'new')]),
        });

        expect(notes().map((note) => note.text())).toEqual(['noteNew: Spring collection 2027']);
    });

    /** @behavior */
    it('tells which workspace and item to open when the merchant uses a note', async () => {
        const { wrapper } = await createWrapper({
            item: item('Community', [
                inWorkspace('Hero ideas', 'changed'),
                inWorkspace('Spring collection 2027', 'changed'),
            ]),
        });

        await wrapper.get('[data-workspace="Hero ideas"]').trigger('click');

        expect(wrapper.emitted('open-workspace')).toEqual([
            [
                'Hero ideas',
                'Community',
            ],
        ]);
    });

    /** @characterization */
    it('shows no note while the server does not know what the workspace does to the item', async () => {
        const { wrapper } = await createWrapper({ item: item('Colour family', [inWorkspace('Hero ideas', null)]) });

        expect(wrapper.find('.sw-experience-studio-overview-workspace-note').exists()).toBe(false);
    });

    /** @characterization */
    it('leaves out the workspace whose list shows the item', async () => {
        const { notes } = await createWrapper({
            item: item('Community', [
                inWorkspace('Hero ideas', 'changed'),
                inWorkspace('Spring collection 2027', 'changed'),
            ]),
            activeWorkspaceId: 'Hero ideas',
        });

        expect(notes().map((note) => note.attributes('data-workspace'))).toEqual(['Spring collection 2027']);
    });

    /** @characterization */
    it('has a look for the picture of a card and one for a table cell', async () => {
        const shipping = item('Shipping', [inWorkspace('Service pages', 'changed')]);
        const card = await createWrapper({ item: shipping });
        const cell = await createWrapper({ item: shipping, variant: 'cell' });

        expect(card.wrapper.classes()).toContain('sw-experience-studio-overview-workspace-note--card');
        expect(cell.wrapper.classes()).toContain('sw-experience-studio-overview-workspace-note--cell');
    });
});
