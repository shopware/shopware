import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewItemWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import { getWorkspaceChange, getWorkspaceNames, getWorkspaceNotes } from './layout-overview-workspace.util';

function item(name: string, workspaces: ContentSystemLayoutOverviewItemWorkspace[]): ContentSystemLayoutOverviewItem {
    return {
        id: name,
        name,
        kind: 'landing_page',
        status: 'published',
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
    change: ContentSystemLayoutOverviewItemWorkspace['change'] = null,
): ContentSystemLayoutOverviewItemWorkspace {
    return { id: name, name, change };
}

/**
 * The workspaces of the Overview, see specs/content/experience-studio/layout-workspaces.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/util/layout-overview-workspace.util', () => {
    const shipping = item('Shipping', [inWorkspace('Service pages', 'changed')]);
    const community = item('Community', [
        inWorkspace('Hero ideas', 'changed'),
        inWorkspace('Spring collection 2027', 'changed'),
    ]);
    const inspiration = item('Inspiration', [inWorkspace('Service pages', 'unchanged')]);
    const lookbook = item('Spring lookbook', [inWorkspace('Spring collection 2027', 'new')]);
    const summerSale = item('Summer sale', []);

    /** @behavior */
    it('names the workspaces of an item for the table', () => {
        expect(getWorkspaceNames(shipping)).toEqual(['Service pages']);
        expect(getWorkspaceNames(community)).toEqual([
            'Hero ideas',
            'Spring collection 2027',
        ]);
        expect(getWorkspaceNames(summerSale)).toEqual([]);
    });

    /** @behavior */
    it('tells what a workspace does to an item', () => {
        expect(getWorkspaceChange(community, 'Hero ideas')).toBe('changed');
        expect(getWorkspaceChange(inspiration, 'Service pages')).toBe('unchanged');
        expect(getWorkspaceChange(lookbook, 'Spring collection 2027')).toBe('new');
        expect(getWorkspaceChange(summerSale, 'Hero ideas')).toBeNull();
    });

    /** @behavior */
    it('gives an item one workspace note for each workspace that changed it or created it', () => {
        expect(getWorkspaceNotes(shipping).map((note) => note.name)).toEqual(['Service pages']);
        expect(getWorkspaceNotes(community).map((note) => note.name)).toEqual([
            'Hero ideas',
            'Spring collection 2027',
        ]);
        expect(getWorkspaceNotes(lookbook).map((note) => note.name)).toEqual(['Spring collection 2027']);
    });

    /** @behavior */
    it('gives no workspace note for a workspace without changes of the item', () => {
        expect(getWorkspaceNotes(inspiration)).toEqual([]);
        expect(getWorkspaceNotes(summerSale)).toEqual([]);
    });

    /** @characterization */
    it('gives no workspace note while the server does not know what the workspace does to the item', () => {
        const unknown = item('Colour family', [inWorkspace('Hero ideas')]);

        expect(getWorkspaceNotes(unknown)).toEqual([]);
        expect(getWorkspaceChange(unknown, 'Hero ideas')).toBeNull();
    });

    /** @characterization */
    it('leaves out the note of the workspace whose list shows the item', () => {
        expect(getWorkspaceNotes(community, 'Hero ideas').map((note) => note.name)).toEqual(['Spring collection 2027']);
    });
});
