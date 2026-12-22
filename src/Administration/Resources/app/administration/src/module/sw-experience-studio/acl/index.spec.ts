import PrivilegesService from 'src/app/service/privileges.service';

/**
 * @sw-package discovery
 */
describe('src/module/sw-experience-studio/acl/index.ts', () => {
    let privileges: PrivilegesService;
    let service: jest.SpyInstance;

    beforeEach(() => {
        privileges = new PrivilegesService();
        service = jest
            .spyOn(Shopware, 'Service')
            .mockImplementation((() => privileges) as unknown as typeof Shopware.Service);

        jest.isolateModules(() => {
            jest.requireActual('./index');
        });
    });

    afterEach(() => {
        service.mockRestore();
    });

    it('lets viewers read landing pages and editors manage their layout assignments', () => {
        const viewer = privileges.getPrivilegeRole('experience_studio.viewer');
        const editor = privileges.getPrivilegeRole('experience_studio.editor');

        expect(viewer?.privileges).toContain('landing_page:read');
        expect(viewer?.privileges).toContain('landing_page_content_layout:read');
        expect(viewer?.privileges).not.toContain('user:read');
        expect(viewer?.privileges).not.toContain('media:read');
        expect(viewer?.privileges).toContain('content_workspace:read');
        for (const [operation, role] of [
            ['create', 'editor'],
            ['update', 'editor'],
            ['delete', 'deleter'],
        ]) {
            expect(viewer?.privileges).not.toContain(`content_workspace:${operation}`);
            expect(privileges.getPrivilegeRole(`experience_studio.${role}`)?.privileges).toContain(
                `content_workspace:${operation}`,
            );
        }
        expect(editor?.privileges).not.toContain('content_layout:create');
        for (const operation of ['create', 'update', 'delete']) {
            expect(editor?.privileges).toContain(`landing_page_content_layout:${operation}`);
            expect(viewer?.privileges).not.toContain(`landing_page_content_layout:${operation}`);
        }
        expect(editor?.dependencies).toContain('experience_studio.viewer');
    });

    /**
     * The preview of a template starts with a product that is visible in its sales channel. The API refuses this search
     * without the read privilege for the visibilities.
     * @behavior
     * @see specs/content/experience-studio/layout-single-editor.md
     * @seeException The decision is the agreed spec ES-SINGLE-EDITOR, which no GitHub thread holds.
     */
    it('lets viewers search the products of a sales channel, but not change their visibility', () => {
        const granted = [
            'viewer',
            'editor',
            'creator',
            'deleter',
        ]
            .flatMap((role) => privileges.getPrivilegeRole(`experience_studio.${role}`)?.privileges ?? [])
            .filter((privilege) => typeof privilege === 'string' && privilege.startsWith('product_visibility:'));

        expect(privileges.getPrivilegeRole('experience_studio.viewer')?.privileges).toContain('product_visibility:read');
        expect(granted).toEqual(['product_visibility:read']);
    });

    it('registers only the standard Experience Studio permissions', () => {
        const entries = privileges.getPrivilegesMappings().map(({ category, parent, key }) => ({ category, parent, key }));

        expect(entries).toEqual([
            { category: 'permissions', parent: 'content', key: 'experience_studio' },
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lets the deleter role delete layouts and workspaces', () => {
        const deleter = privileges.getPrivilegeRole('experience_studio.deleter');

        expect(deleter?.privileges).toEqual([
            'content_layout:delete',
            'content_workspace:delete',
        ]);
        expect(deleter?.dependencies).toEqual(['experience_studio.viewer']);
    });

    /**
     * A privilege of the assignment entities would allow the change of any assignment through the generic API. The
     * server deletes the assignments of a layout with the layout, so the deleter role needs none.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lets only the editor role change assignments @spec:ES-MANAGE-052', () => {
        const changesAssignments = (role: string) =>
            (privileges.getPrivilegeRole(`experience_studio.${role}`)?.privileges ?? []).filter(
                (privilege) => typeof privilege === 'string' && /_content_layout:(create|update|delete)$/.test(privilege),
            );

        expect(changesAssignments('editor')).toHaveLength(9);
        expect(changesAssignments('viewer')).toEqual([]);
        expect(changesAssignments('creator')).toEqual([]);
        expect(changesAssignments('deleter')).toEqual([]);
    });

    /**
     * A privilege to create or delete landing pages would allow the change of any landing page through the generic
     * API. The server creates and deletes the landing pages of a page itself, so no role needs one.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('grants no privilege that changes landing pages @spec:ES-MANAGE-051', () => {
        const granted = [
            'viewer',
            'editor',
            'creator',
            'deleter',
        ]
            .flatMap((role) => privileges.getPrivilegeRole(`experience_studio.${role}`)?.privileges ?? [])
            .filter((privilege): privilege is string => typeof privilege === 'string');

        expect(granted).toContain('landing_page:read');
        expect(granted.filter((privilege) => /^landing_page(_sales_channel|_translation)?:/.test(privilege))).toEqual([
            'landing_page:read',
        ]);
    });

    it('lets the editor role translate content layouts', () => {
        expect(privileges.getPrivilegeRole('experience_studio.editor')?.privileges).toContain('content_layout:translate');
    });

    it('does not expose a separate translator role', () => {
        expect(privileges.existsPrivilege('experience_studio.translator')).toBe(false);
    });
});
