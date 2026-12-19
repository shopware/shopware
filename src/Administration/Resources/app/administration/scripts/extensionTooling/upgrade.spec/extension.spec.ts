/**
 * @sw-package framework
 *
 * Extensions named by path via --extension: found from their folder without
 * var/plugins.json, upgraded wherever they lie, and held to their own folder.
 */

import fs from 'fs';
import path from 'path';
import { upgradeExtensions } from '../upgrade';
import { discoverProjectsFromBundles, extensionBundles } from '../setup-discovery';
import { cleanupTempProject, createTempProject, writeFile } from '../test-helpers';
import { commitAll, createUpgradeProject, writePlugin } from './fixtures';

jest.setTimeout(120_000);

const ADMIN_SOURCE = 'Resources/app/administration/src';

function writeComposer(extensionRoot: string, pluginClass: string): void {
    writeFile(
        path.join(extensionRoot, 'composer.json'),
        `${JSON.stringify({ extra: { 'shopware-plugin-class': pluginClass } })}\n`,
    );
}

describe('scripts/extensionTooling/upgrade --extension', () => {
    let projectRoot: string;
    let administrationRoot: string;
    let outside: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createUpgradeProject('sw-tooling-upgrade-extension-'));
        outside = createTempProject('sw-tooling-upgrade-standalone-');
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
        cleanupTempProject(outside);
    });

    describe('folder discovery', () => {
        it('names the plugin bundle after its plugin class and every other bundle after its folder', () => {
            const root = path.join(outside, 'ci-checkout');

            writeComposer(root, 'Swag\\Commercial\\SwagCommercial');
            writeFile(path.join(root, 'src', ADMIN_SOURCE, 'main.js'), 'export {};');
            writeFile(path.join(root, 'src/B2B/QuoteManagement', ADMIN_SOURCE, 'main.js'), 'export {};');
            writeFile(path.join(root, 'node_modules/acme/src', ADMIN_SOURCE, 'main.js'), 'export {};');
            writeFile(path.join(root, 'vendor/acme/plugin/src', ADMIN_SOURCE, 'main.js'), 'export {};');
            writeFile(path.join(root, 'tests/fixtures', ADMIN_SOURCE, 'main.js'), 'export {};');

            const bundles = extensionBundles(root);

            expect(bundles).toEqual([
                {
                    technicalName: 'QuoteManagement',
                    basePath: path.join(root, 'src/B2B/QuoteManagement'),
                    administration: { path: ADMIN_SOURCE },
                },
                {
                    technicalName: 'SwagCommercial',
                    basePath: path.join(root, 'src'),
                    administration: { path: ADMIN_SOURCE },
                },
            ]);

            const projects = discoverProjectsFromBundles(projectRoot, administrationRoot, bundles, [root]);

            expect(projects).toHaveLength(1);
            expect(projects[0]).toMatchObject({
                name: 'ci-checkout',
                technicalNames: ['QuoteManagement', 'SwagCommercial'],
                basePath: path.relative(projectRoot, root).split(path.sep).join('/'),
            });
            expect(projects[0].targets).toHaveLength(2);
        });

        it('finds the sources of an app in the folder itself', () => {
            const root = path.join(outside, 'AcmeApp');

            writeFile(path.join(root, ADMIN_SOURCE, 'main.js'), 'export {};');

            expect(extensionBundles(root)).toEqual([
                { technicalName: 'AcmeApp', basePath: root, administration: { path: ADMIN_SOURCE } },
            ]);
        });

        it('keeps sources out that leave the named folder through a symlink', () => {
            const root = path.join(outside, 'AcmeLinked');
            const elsewhere = path.join(outside, 'elsewhere');

            writeFile(path.join(elsewhere, 'app/administration/src/main.js'), 'export {};');
            fs.mkdirSync(path.join(root, 'src'), { recursive: true });
            fs.symlinkSync(elsewhere, path.join(root, 'src/Resources'), 'dir');

            const projects = discoverProjectsFromBundles(
                projectRoot,
                administrationRoot,
                [{ technicalName: 'AcmeLinked', basePath: path.join(root, 'src'), administration: { path: ADMIN_SOURCE } }],
                [root],
            );

            expect(projects).toEqual([]);
        });
    });

    it('upgrades an extension outside the project that var/plugins.json does not list', async () => {
        const root = path.join(outside, 'swag-standalone');
        const template = path.join(root, 'src', ADMIN_SOURCE, 'page/acme-list/acme-list.html.twig');

        writePlugin(outside, 'swag-standalone');
        writeComposer(root, 'Swag\\Standalone\\SwagStandalone');

        const untracked = await upgradeExtensions({ projectRoot, administrationRoot, extensions: [root], write: true });

        expect(untracked.exitCode).toBe(1);
        expect(untracked.fatalDiagnostics.join('\n')).toContain('is not tracked by git');
        expect(fs.readFileSync(template, 'utf8')).toContain('<sw-button');

        commitAll(root);

        const result = await upgradeExtensions({ projectRoot, administrationRoot, extensions: [root], write: true });

        expect(result.exitCode).toBe(0);
        expect(result.extensionPaths).toEqual([root]);
        expect(result.extensions.map(({ name, basePath }) => ({ name, basePath }))).toEqual([
            { name: 'swag-standalone', basePath: path.relative(projectRoot, root).split(path.sep).join('/') },
        ]);
        expect(result.extensions[0].codemods.find((report) => report.codemod.id === 'mt-components')).toMatchObject({
            changes: 1,
        });
        expect(fs.readFileSync(template, 'utf8')).toContain('<mt-button');
    });

    it('upgrades a vendor-installed extension named by a path relative to the project root', async () => {
        writePlugin(projectRoot, 'vendor/acme/vendor-upgrade');
        commitAll(path.join(projectRoot, 'vendor/acme/vendor-upgrade'));

        const result = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            extensions: ['vendor/acme/vendor-upgrade'],
            write: true,
        });

        expect(result.exitCode).toBe(0);
        expect(result.extensionPaths).toEqual(['vendor/acme/vendor-upgrade']);
        expect(result.extensions.map((extension) => [extension.name, extension.skipped])).toEqual([
            ['vendor-upgrade', undefined],
        ]);
        expect(
            fs.readFileSync(
                path.join(projectRoot, 'vendor/acme/vendor-upgrade/src', ADMIN_SOURCE, 'page/acme-list/acme-list.html.twig'),
                'utf8',
            ),
        ).toContain('<mt-button');
    });

    it('upgrades a folder once when it is named twice or through a symlink', async () => {
        const plugin = path.join(projectRoot, 'custom/plugins/AcmeUpgrade');
        const alias = path.join(outside, 'AcmeAlias');

        fs.symlinkSync(plugin, alias, 'dir');

        const result = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            extensions: ['custom/plugins/AcmeUpgrade', plugin, alias],
        });

        expect(result.fatalDiagnostics).toEqual([]);
        expect(result.extensionPaths).toEqual(['custom/plugins/AcmeUpgrade']);
        expect(result.extensions.map((extension) => extension.name)).toEqual(['AcmeUpgrade']);
    });

    it('reports a folder without Administration sources as skipped', async () => {
        writeComposer(path.join(outside, 'AcmeBackendOnly'), 'Acme\\AcmeBackendOnly');

        const result = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            extensions: [path.join(outside, 'AcmeBackendOnly')],
        });

        expect(result.exitCode).toBe(0);
        expect(result.extensions).toEqual([
            expect.objectContaining({
                name: 'AcmeBackendOnly',
                skipped: 'no Administration sources found (no Resources/app/administration/src folder)',
            }),
        ]);
    });

    it('refuses folders that do not exist, lie inside each other or hold the Administration', async () => {
        const missing = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            extensions: ['custom/plugins/AcmeMissing'],
        });

        expect(missing.exitCode).toBe(1);
        expect(missing.fatalDiagnostics).toEqual(['--extension names no folder: custom/plugins/AcmeMissing']);

        const plugin = path.join(projectRoot, 'custom/plugins/AcmeUpgrade');
        const overlapping = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            extensions: [plugin, `${plugin}/src`],
        });

        expect(overlapping.exitCode).toBe(1);
        expect(overlapping.fatalDiagnostics).toEqual([
            `--extension folders overlap: ${plugin} contains ${plugin}/src. Name each extension once.`,
        ]);
        expect(overlapping.extensions).toEqual([]);

        const shop = await upgradeExtensions({ projectRoot, administrationRoot, extensions: ['.'] });

        expect(shop.exitCode).toBe(1);
        expect(shop.fatalDiagnostics).toEqual([
            `--extension folder ${projectRoot} contains the Administration. Name the folder of one extension.`,
        ]);
    });
});
