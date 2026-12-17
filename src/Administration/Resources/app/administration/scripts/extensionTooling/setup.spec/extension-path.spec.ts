/**
 * @sw-package framework
 *
 * `--extension=<path>`: setup reads the one named extension from its folder
 * instead of var/plugins.json, also when the folder lies outside the project
 * root, and treats it as a writable extension like one in custom/plugins.
 */

import fs from 'fs';
import path from 'path';
import { canHoldBaseline } from '../baseline';
import { setupExtensionTooling } from '../setup';
import { extensionBundles } from '../setup-discovery';
import { isPlatformProject } from '../shared';
import { cleanupTempProject, createTempProject, writeFile } from '../test-helpers';
import { createSetupProject } from './fixtures';

describe('scripts/extensionTooling/setup --extension', () => {
    let projectRoot: string;
    let administrationRoot: string;
    let outside: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createSetupProject('sw-tooling-setup-extension-'));
        outside = createTempProject('sw-tooling-extension-outside-');
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
        cleanupTempProject(outside);
    });

    function writePlugin(root: string): void {
        writeFile(
            path.join(root, 'composer.json'),
            JSON.stringify({ extra: { 'shopware-plugin-class': 'Swag\\Probe\\SwagProbe' } }),
        );
        writeFile(path.join(root, 'src/Resources/app/administration/src/main.ts'), ['export {};']);
    }

    it('names the bundles of a folder after the plugin class, and other bundles after their folder', () => {
        const extensionRoot = path.join(outside, 'probe-checkout');

        writePlugin(extensionRoot);
        writeFile(path.join(extensionRoot, 'src/Extra/Resources/app/administration/src/main.ts'), ['export {};']);
        // Neither installed dependencies nor a generated bridge are sources of the extension.
        writeFile(path.join(extensionRoot, 'node_modules/dep/Resources/app/administration/src/main.ts'), ['export {};']);

        expect(extensionBundles(extensionRoot)).toEqual([
            {
                technicalName: 'Extra',
                basePath: path.join(extensionRoot, 'src', 'Extra'),
                administration: { path: 'Resources/app/administration/src' },
            },
            {
                technicalName: 'SwagProbe',
                basePath: path.join(extensionRoot, 'src'),
                administration: { path: 'Resources/app/administration/src' },
            },
        ]);
    });

    it('sets up an extension outside the project root without var/plugins.json', () => {
        const extensionRoot = path.join(outside, 'SwagProbe');

        writePlugin(extensionRoot);

        const result = setupExtensionTooling({ projectRoot, administrationRoot, extension: extensionRoot });
        const [project] = result.manifest.projects;

        expect(result.manifest.projects).toHaveLength(1);
        expect(project).toMatchObject({
            name: 'SwagProbe',
            technicalNames: ['SwagProbe'],
            vendor: false,
            external: true,
        });
        expect(project.basePath.startsWith('../')).toBe(true);
        expect(path.resolve(projectRoot, project.basePath)).toBe(extensionRoot);
        // Bridged like an extension in custom/plugins: bridge and scaffolded configs land in the extension.
        expect(project.targets[0].bridgePresent).toBe(true);
        expect(project.targets[0].tsconfig).toMatchObject({ composes: true });
        expect(fs.existsSync(path.join(extensionRoot, 'src/Resources/app/administration/.shopware/tsconfig.json'))).toBe(
            true,
        );
        expect(isPlatformProject(project)).toBe(false);
        expect(canHoldBaseline(project)).toBe(true);
    });

    it('groups every bundle below the named folder into one extension', () => {
        const extensionRoot = path.join(outside, 'Suite');

        writeFile(path.join(extensionRoot, 'composer.json'), '{}\n');

        for (const bundle of ['BundleA', 'BundleB']) {
            writeFile(path.join(extensionRoot, 'src', bundle, 'Resources/app/administration/src/main.ts'), ['export {};']);
        }

        const result = setupExtensionTooling({ projectRoot, administrationRoot, extension: extensionRoot });

        expect(result.manifest.projects).toHaveLength(1);
        expect(result.manifest.projects[0].technicalNames).toEqual(['BundleA', 'BundleB']);
        expect(result.manifest.projects[0].targets).toHaveLength(2);
    });

    it('fails with the folder in the message when it does not exist', () => {
        expect(() =>
            setupExtensionTooling({ projectRoot, administrationRoot, extension: path.join(outside, 'missing') }),
        ).toThrow(`The extension folder ${path.join(outside, 'missing')} given via --extension does not exist.`);
    });
});
