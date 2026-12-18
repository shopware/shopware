import './index';

jest.mock('./acl', () => jest.fn());

/** @sw-package discovery */
describe('Experience Studio workspace routes', () => {
    it('registers a loadable grid editor', async () => {
        const loadEditor = Shopware.Component.getComponentRegistry().get('sw-experience-studio-grid-editor');

        expect(loadEditor).toBeDefined();
        expect(await loadEditor?.()).toBeTruthy();
    });

    it('uses the workspace canvas editor for every editor route', () => {
        const routes = Shopware.Module.getModuleRegistry().get('sw-experience-studio')?.routes;

        expect(routes?.size).toBe(4);
        for (const name of ['editor', 'workspace', 'detail']) {
            expect(routes?.get(`sw.experience.studio.${name}`)?.components).toEqual({
                default: 'sw-experience-studio-detail',
            });
        }
        expect(routes?.has('sw.experience.studio.create')).toBe(false);
    });

    /**
     * The module opens on the Overview, in its own browser tab and without the navigation of the Administration.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('opens on the Overview in a new tab without the navigation of the Administration', () => {
        const module = Shopware.Module.getModuleRegistry().get('sw-experience-studio');

        expect(module?.routes.get('sw.experience.studio.index')?.components).toEqual({
            default: 'sw-experience-studio-overview',
        });
        for (const route of module?.routes.values() ?? []) {
            expect((route.meta as { noNav?: boolean } | undefined)?.noNav).toBe(true);
        }
        expect(module?.navigation?.[0]).toEqual(
            expect.objectContaining({ path: 'sw.experience.studio.index', target: '_blank' }),
        );
    });
});
