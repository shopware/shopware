/**
 * @sw-package framework
 *
 * The routes of the snapshot against the module factory with the major flags off, whichever flags the run has.
 */
import { routesIn } from './runtime-routes';
import type { RoutesInState } from './runtime-routes';

describe('scripts/generate-public-api/read/admin-modules against the module factory in the current state', () => {
    let routes: RoutesInState;

    beforeAll(() => {
        routes = routesIn('current');
    });

    /** @characterization */
    it('lists every module that registers, with the name, the path, the parent and the details of every route', () => {
        expect(Object.keys(routes.snapshot).length).toBeGreaterThan(60);
        expect(routes.snapshot).toEqual(routes.registry);
    });

    /**
     * A route that the reader could not read was missing from the snapshot, and the check against the registry
     * skipped the module with the note.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23701
     */
    it('reads the routes of every module without a note, so that no route goes missing unnoticed', () => {
        expect(routes.notes).toEqual([]);
    });
});
