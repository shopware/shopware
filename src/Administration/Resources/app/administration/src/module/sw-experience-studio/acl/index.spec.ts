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
     * The deleter role granted the delete privileges of the assignment entities, and so allowed the change of any
     * assignment through the generic API without the editor role. The server now deletes the assignments of a layout
     * with the layout.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24358#discussion_r4946903288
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
     * The creator and deleter roles granted `landing_page:create` and `landing_page:delete` for the landing pages of a
     * page, and so allowed any landing page through the generic API. The server now creates and deletes the landing
     * pages of a page itself.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24358#discussion_r4945932398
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
