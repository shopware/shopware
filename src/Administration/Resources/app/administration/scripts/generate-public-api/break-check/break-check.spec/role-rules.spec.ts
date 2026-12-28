/**
 * @sw-package framework
 *
 * What the break check reports for an ACL role that selects or grants less or more: an item that the role no
 * longer resolves to, an item that it still resolves to through its other items, and a new item.
 */
import { buildModel } from '../../read/build-model';
import type { SourceTree } from '../../source/source-tree';
import { OPTIONS, treeOf } from '../../testing/example-components';
import { ACL_FILE, exampleAcl } from '../../testing/example-registries';
import { classifyChanges } from '../break-check';
import type { Finding } from '../finding';

function check(before: SourceTree, after: SourceTree): Finding[] {
    return classifyChanges(buildModel(before, OPTIONS), buildModel(after, OPTIONS));
}

/** One line per finding: its group, its rule and its element. */
function summary(findings: Finding[]): string[] {
    return findings.map(({ group, rule, element }) => `${group}  ${rule}  ${element}`);
}

/**
 * Plugin roles that depend on a core role lost rights unnoticed when the core role lost a dependency or a
 * privilege.
 * @regression
 * @see https://github.com/shopware/shopware/pull/23713
 */
describe('scripts/generate-public-api/break-check/break-check rules for what a role selects and grants', () => {
    interface Lists {
        dependencies?: string[];
        privileges?: string[];
    }

    const MEDIA =
        "Shopware.Service('privileges').addPrivilegeMappingEntry({ category: 'permissions', parent: null, key: 'media', roles: { viewer: { privileges: ['media:read', 'media_folder:read'] } } });";
    const MEDIA_VIEWER = "Shopware.Service('privileges').getPrivileges('media.viewer')";

    /** The roles of `example` with these lists, each item on a line of its own, beside the role `media.viewer`. */
    function exampleRoles(roles: Record<string, Lists>, { withMedia = true } = {}): SourceTree {
        const items = (list: string[]) => list.map((item) => `\n                ${item},`).join('');
        const body = Object.entries(roles)
            .map(
                ([name, { dependencies = [], privileges = [] }]) =>
                    `        ${name}: {\n            dependencies: [${items(dependencies)}],\n            privileges: [${items(privileges)}],\n        },`,
            )
            .join('\n');
        const acl = exampleAcl(body);

        return treeOf({
            [ACL_FILE]: acl.read(ACL_FILE),
            ...(withMedia ? { 'src/module/sw-media/acl/index.js': MEDIA } : {}),
        });
    }

    function editor(lists: Lists): SourceTree {
        return exampleRoles({ editor: lists });
    }

    /** @regression */
    it('reports a privilege that a role no longer grants as a break', () => {
        const before = editor({ privileges: ["'example:update'", "'example_media:create'"] });

        expect(check(before, editor({ privileges: ["'example:update'"] }))).toMatchObject([
            {
                group: 'Break',
                rule: 'privilege_grant_missing',
                element: 'acl:sw-example/privilege:example.editor/grant:example_media:create',
                explanation:
                    'The privilege example.editor no longer grants example_media:create, so a role that gets example.editor in the role editor from now on lacks example_media:create, and so does a plugin role that depends on example.editor.',
                fix: 'pattern "Removal". Keep example_media:create in the privileges of example.editor and mark it /** @deprecated tag:v6.8.0 - Will be removed. */.',
            },
        ]);
    });

    /** @regression */
    it('reports a dependency that a role lost as a break', () => {
        const before = editor({ dependencies: ["'example.viewer'", "'media.viewer'"] });

        expect(check(before, editor({ dependencies: ["'example.viewer'"] }))).toMatchObject([
            {
                group: 'Break',
                rule: 'privilege_dependency_missing',
                element: 'acl:sw-example/privilege:example.editor/dependency:media.viewer',
                explanation:
                    'The privilege example.editor no longer depends on media.viewer, so a role that gets example.editor in the role editor from now on no longer gets media.viewer and what it grants, and so does a plugin role that depends on example.editor.',
            },
        ]);
    });

    /** @regression */
    it('names the role of a getPrivileges call that a role no longer makes', () => {
        const before = editor({ privileges: [MEDIA_VIEWER] });

        expect(check(before, editor({}))).toMatchObject([
            {
                group: 'Break',
                rule: 'privilege_grant_missing',
                element: 'acl:sw-example/privilege:example.editor/grant:getPrivileges(media.viewer)',
                explanation:
                    'The privilege example.editor no longer grants the privileges of media.viewer, so a role that gets example.editor in the role editor from now on lacks the privileges of media.viewer, and so does a plugin role that depends on example.editor.',
                fix: "pattern \"Removal\". Keep Shopware.Service('privileges').getPrivileges('media.viewer') in the privileges of example.editor and mark it /** @deprecated tag:v6.8.0 - Will be removed. */.",
            },
        ]);
    });

    /** @regression */
    it('tells that a role still grants a privilege that moved into a role it depends on', () => {
        const before = exampleRoles({
            viewer: {},
            editor: { dependencies: ["'example.viewer'"], privileges: ["'example:read'", "'example:update'"] },
        });
        const after = exampleRoles({
            viewer: { privileges: ["'example:read'"] },
            editor: { dependencies: ["'example.viewer'"], privileges: ["'example:update'"] },
        });

        expect(summary(check(before, after))).toEqual([
            'Info  privilege_grant_added  acl:sw-example/privilege:example.viewer',
            'Info  privilege_grant_indirect  acl:sw-example/privilege:example.editor/grant:example:read',
        ]);
    });

    /** @regression */
    it('tells that a role still selects a dependency that another dependency selects', () => {
        const roles = (creator: string[]) =>
            exampleRoles({
                viewer: {},
                editor: { dependencies: ["'example.viewer'"] },
                creator: { dependencies: creator },
            });

        expect(check(roles(["'example.editor'", "'example.viewer'"]), roles(["'example.editor'"]))).toMatchObject([
            {
                group: 'Info',
                rule: 'privilege_dependency_indirect',
                element: 'acl:sw-example/privilege:example.creator/dependency:example.viewer',
                explanation:
                    'The privilege example.creator no longer lists example.viewer, but still depends on example.viewer through its other dependencies and privileges, so a role that gets example.creator gets the same privileges.',
            },
        ]);
    });

    /** @regression */
    it('reports a dropped dependency that the role only reaches through a getPrivileges call as a break', () => {
        const roles = (creator: string[]) =>
            exampleRoles({
                viewer: {},
                editor: { privileges: ["Shopware.Service('privileges').getPrivileges('example.viewer')"] },
                creator: { dependencies: creator },
            });

        expect(summary(check(roles(["'example.editor'", "'example.viewer'"]), roles(["'example.editor'"])))).toEqual([
            'Break  privilege_dependency_missing  acl:sw-example/privilege:example.creator/dependency:example.viewer',
        ]);
    });

    /** @regression */
    it('reports a dropped dependency as a break when the service reaches its role through a getPrivileges call first', () => {
        const roles = (creator: string[]) =>
            exampleRoles({
                viewer: {},
                reader: { privileges: ["Shopware.Service('privileges').getPrivileges('example.viewer')"] },
                editor: { dependencies: ["'example.viewer'"] },
                creator: { dependencies: creator },
            });
        const before = roles(["'example.reader'", "'example.editor'", "'example.viewer'"]);

        expect(summary(check(before, roles(["'example.reader'", "'example.editor'"])))).toEqual([
            'Break  privilege_dependency_missing  acl:sw-example/privilege:example.creator/dependency:example.viewer',
        ]);
    });

    /** @regression */
    it('reports a dropped dependency as a break when the role that also selected it is gone', () => {
        const before = exampleRoles({
            viewer: {},
            editor: { dependencies: ["'example.viewer'"] },
            creator: { dependencies: ["'example.editor'", "'example.viewer'"] },
        });
        const after = exampleRoles({ viewer: {}, creator: { dependencies: ["'example.editor'"] } });

        expect(summary(check(before, after))).toEqual([
            'Break  privilege_dependency_missing  acl:sw-example/privilege:example.creator/dependency:example.viewer',
            'Break  privilege_missing  acl:sw-example/privilege:example.editor',
        ]);
    });

    /** @regression */
    it('follows dependencies that select each other', () => {
        const roles = (creator: string[]) =>
            exampleRoles({
                viewer: { dependencies: ["'example.editor'"] },
                editor: { dependencies: ["'example.viewer'"] },
                creator: { dependencies: creator },
            });

        expect(summary(check(roles(["'example.editor'", "'example.viewer'"]), roles(["'example.editor'"])))).toEqual([
            'Info  privilege_dependency_indirect  acl:sw-example/privilege:example.creator/dependency:example.viewer',
        ]);
    });

    /** @regression */
    it('reports a dropped getPrivileges call as a break when its role is gone', () => {
        const before = editor({ privileges: [MEDIA_VIEWER] });
        const after = exampleRoles({ editor: {} }, { withMedia: false });

        expect(summary(check(before, after))).toEqual([
            'Break  privilege_grant_missing  acl:sw-example/privilege:example.editor/grant:getPrivileges(media.viewer)',
            'Break  privilege_missing  acl:sw-media/privilege:media.viewer',
        ]);
    });

    /** @regression */
    it('tells that a role grants the same after a getPrivileges call and its privileges replace each other', () => {
        const call = editor({ privileges: [MEDIA_VIEWER] });
        const written = editor({ privileges: ["'media:read'", "'media_folder:read'"] });

        expect(summary(check(call, written))).toEqual([
            'Info  privilege_grant_added  acl:sw-example/privilege:example.editor',
            'Info  privilege_grant_indirect  acl:sw-example/privilege:example.editor/grant:getPrivileges(media.viewer)',
        ]);
        expect(summary(check(written, call))).toEqual([
            'Info  privilege_grant_added  acl:sw-example/privilege:example.editor',
            'Info  privilege_grant_indirect  acl:sw-example/privilege:example.editor/grant:media:read',
            'Info  privilege_grant_indirect  acl:sw-example/privilege:example.editor/grant:media_folder:read',
        ]);
    });

    /** @regression */
    it('allows a removal that a marker above the item announced in a released version', () => {
        const before = editor({
            dependencies: ["/** @deprecated tag:v6.7.0 - Will be removed. */\n                'media.viewer'"],
            privileges: ["/** @deprecated tag:v6.7.0 - Will be removed. */\n                'example_media:create'"],
        });

        expect(check(before, editor({}))).toMatchObject([
            {
                group: 'Allowed',
                rule: 'deprecated_removal',
                element: 'acl:sw-example/privilege:example.editor/dependency:media.viewer',
                explanation:
                    'The dependency media.viewer carries @deprecated tag:v6.7.0, which announced that it goes away.',
            },
            {
                group: 'Allowed',
                rule: 'deprecated_removal',
                element: 'acl:sw-example/privilege:example.editor/grant:example_media:create',
                explanation:
                    'The granted privilege example_media:create carries @deprecated tag:v6.7.0, which announced that it goes away.',
            },
        ]);
    });

    /** @regression */
    it('tells that a role selects and grants more, which breaks nothing', () => {
        const after = editor({ dependencies: ["'example.viewer'"], privileges: ["'example:update'"] });

        expect(check(editor({}), after)).toMatchObject([
            {
                group: 'Info',
                rule: 'privilege_dependency_added',
                explanation:
                    'The privilege example.editor now also depends on example.viewer, so a role that gets example.editor in the role editor from now on gets more rights.',
            },
            {
                group: 'Info',
                rule: 'privilege_grant_added',
                explanation:
                    'The privilege example.editor now also grants example:update, so a role that gets example.editor in the role editor from now on gets more rights.',
            },
        ]);
    });
});
