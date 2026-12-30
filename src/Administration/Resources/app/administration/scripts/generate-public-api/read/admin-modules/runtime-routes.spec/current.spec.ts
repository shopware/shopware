/**
 * @sw-package framework
 *
 * The routes and navigation ids of the snapshot against the module factory with the major flags off, whichever
 * flags the run has.
 */
import { modulesIn, UNRESOLVED_HINT } from './runtime-routes';
import type { ModulesInState } from './runtime-routes';

describe('scripts/generate-public-api/read/admin-modules against the module factory in the current state', () => {
    let modules: ModulesInState;

    beforeAll(() => {
        modules = modulesIn('current');
    });

    /** @characterization */
    it('lists every module that registers, with the details of every route and the id of every navigation entry', () => {
        expect(Object.keys(modules.snapshot).length).toBeGreaterThan(60);
        expect(modules.snapshot).toEqual(modules.registry);
    });

    /**
     * A route that the reader could not read was missing from the snapshot, and the check against the registry
     * skipped the module with the note.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23701
     */
    it('reads every module without a note, so that no route or navigation id goes missing unnoticed', () => {
        expect(modules.notes, UNRESOLVED_HINT).toEqual([]);
    });
});
