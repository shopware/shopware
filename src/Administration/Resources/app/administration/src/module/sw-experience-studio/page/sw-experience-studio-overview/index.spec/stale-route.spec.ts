/**
 * @sw-package discovery
 */
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import { getExperienceStudioShellStore } from '../../../store/experience-studio-shell.store';
import { mountOverview, overviewItem } from './overview-page.fixtures';

const SPRING_ID = 'a'.repeat(32);
const LEGAL_ID = 'b'.repeat(32);
const DELETED_ID = 'f'.repeat(32);

const spring: ContentSystemLayoutOverviewWorkspace = {
    id: SPRING_ID,
    name: 'Spring collection 2027',
    itemCount: 1,
    createdAt: '2026-11-20T08:00:00.000+00:00',
    createdBy: null,
};
const legal: ContentSystemLayoutLabel = { id: LEGAL_ID, name: 'Legal', color: 'grey', itemCount: 1 };

const inSpring = overviewItem({
    name: 'Summer sale',
    workspaces: [{ id: SPRING_ID, name: spring.name, change: null }],
    labelIds: [LEGAL_ID],
});
const elsewhere = overviewItem({ name: 'Inspiration' });

/**
 * A route that names a workspace or a label that does not exist, from an old link or after a different user deleted
 * it. The server ignores the unknown id, so the Overview drops it from the route: the filters that it shows are the
 * ones that the request applies.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview stale route', () => {
    let view: Awaited<ReturnType<typeof mountOverview>>;

    afterEach(() => {
        view?.wrapper.unmount();
        jest.restoreAllMocks();
        getExperienceStudioShellStore().$reset();
    });

    /** @characterization */
    it('drops a workspace that does not exist and applies the filters of the route', async () => {
        view = await mountOverview({
            items: [inSpring, elsewhere],
            workspaces: [spring],
            query: { workspace: DELETED_ID, inWorkspace: '1' },
        });

        expect(view.route.query).toEqual({ inWorkspace: '1' });
        expect(view.router.push).not.toHaveBeenCalled();
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ workspaceId: null, inWorkspace: true }),
        );
        expect(view.listedNames()).toEqual(['Summer sale']);
    });

    /** @characterization */
    it('drops a label that does not exist and applies the label filter of the route', async () => {
        view = await mountOverview({
            items: [inSpring, elsewhere],
            labels: [legal],
            query: { label: DELETED_ID, labels: LEGAL_ID },
        });

        expect(view.route.query).toEqual({ labels: LEGAL_ID });
        expect(view.router.push).not.toHaveBeenCalled();
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ labelId: null, labelIds: [LEGAL_ID] }),
        );
        expect(view.listedNames()).toEqual(['Summer sale']);
    });

    /** @characterization */
    it('keeps a workspace and a label that exist', async () => {
        view = await mountOverview({
            items: [inSpring, elsewhere],
            workspaces: [spring],
            labels: [legal],
            query: { workspace: SPRING_ID },
        });

        expect(view.route.query).toEqual({ workspace: SPRING_ID });
        expect(view.listedNames()).toEqual(['Summer sale']);

        view.wrapper.unmount();
        jest.restoreAllMocks();
        view = await mountOverview({ items: [inSpring, elsewhere], labels: [legal], query: { label: LEGAL_ID } });

        expect(view.route.query).toEqual({ label: LEGAL_ID });
        expect(view.listedNames()).toEqual(['Summer sale']);
    });
});
