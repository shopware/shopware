/**
 * @sw-package framework
 *
 * The public API data that setup writes for `check --target`: one file below
 * var/, rebuilt on every run, and a warning instead of a failure when the
 * Administration cannot be read.
 */

import fs from 'fs';
import path from 'path';
import { createFlagContext } from '../../generate-public-api/model/flag-states';
import { currentSnapshotOptions } from '../../generate-public-api/source/checkout';
import { renderSetupReport } from '../report';
import { setupExtensionTooling } from '../setup';
import { STATE_DIR } from '../shared';
import { cleanupTempProject, warningText, writeAdminComponents, writeFile, writePluginsConfig } from '../test-helpers';
import { createSetupProject } from './fixtures';

const DATA_FILE = `${STATE_DIR}/public-api.json`;

const { majorFlag, majorVersion } = createFlagContext(currentSnapshotOptions());

describe('scripts/extensionTooling/setup public API data', () => {
    let projectRoot: string;
    let administrationRoot: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createSetupProject('sw-tooling-setup-public-api-'));
        writePluginsConfig(projectRoot, []);
        writeAdminComponents(administrationRoot, [
            { name: 'sw-example-card', template: '{% block sw_example_card %}{% endblock %}' },
        ]);
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
    });

    function dataFile(): string {
        return path.join(projectRoot, DATA_FILE);
    }

    /** @characterization */
    it('writes the data of the installed Administration and names its major in the manifest', () => {
        const result = setupExtensionTooling({ projectRoot, administrationRoot });
        const data = JSON.parse(fs.readFileSync(dataFile(), 'utf8')) as { majorFlag: string; units: object };

        expect(result.writes).toContainEqual({ file: DATA_FILE, state: 'created' });
        expect(data.majorFlag).toBe(majorFlag);
        expect(data.units).toHaveProperty('component:sw-example-card');
        expect(result.manifest.publicApi).toEqual({ majorFlag, majorVersion });
        expect(result.manifest.version).toBe(3);
    });

    /**
     * Themes override the Administration components of the Storefront, which the data did not cover.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('covers the Administration sources of the installed Storefront, but not those of an extension', () => {
        const writeComponent = (sourcePath: string, name: string) => {
            writeFile(
                path.join(projectRoot, sourcePath, 'main.js'),
                `Shopware.Component.register('${name}', () => import('./${name}'));`,
            );
            writeFile(path.join(projectRoot, sourcePath, name, 'index.js'), [
                `import template from './${name}.html.twig';`,
                'export default { template };',
            ]);
            writeFile(
                path.join(projectRoot, sourcePath, name, `${name}.html.twig`),
                `{% block ${name.replaceAll('-', '_')} %}{% endblock %}`,
            );
        };
        writePluginsConfig(projectRoot, [
            {
                technicalName: 'storefront',
                basePath: 'vendor/shopware/storefront/',
                administrationPath: 'Resources/app/administration/src',
            },
            {
                technicalName: 'acme-theme',
                basePath: 'custom/plugins/AcmeTheme/src/',
                administrationPath: 'Resources/app/administration/src',
            },
        ]);
        writeComponent('vendor/shopware/storefront/Resources/app/administration/src', 'sw-theme-example-detail');
        writeComponent('custom/plugins/AcmeTheme/src/Resources/app/administration/src', 'acme-theme-card');

        setupExtensionTooling({ projectRoot, administrationRoot });
        const { units } = JSON.parse(fs.readFileSync(dataFile(), 'utf8')) as { units: Record<string, { elements: object }> };

        expect(units['component:sw-theme-example-detail'].elements).toHaveProperty('sw_theme_example_detail');
        expect(units).toHaveProperty('component:sw-example-card');
        expect(units).not.toHaveProperty('component:acme-theme-card');
    });

    /** @characterization */
    it('names the major in the setup report', () => {
        const report = renderSetupReport(setupExtensionTooling({ projectRoot, administrationRoot }));

        expect(report).toContain(`Public API data: ${majorVersion.slice(1, -2)} (${majorFlag})`);
    });

    /** @characterization */
    it('leaves the file unchanged on a second run', () => {
        setupExtensionTooling({ projectRoot, administrationRoot });

        const secondRun = setupExtensionTooling({ projectRoot, administrationRoot });

        expect(secondRun.writes).toContainEqual({ file: DATA_FILE, state: 'unchanged' });
        expect(secondRun.changed).toBe(false);
    });

    /** @characterization */
    it('writes nothing with --check', () => {
        const result = setupExtensionTooling({ projectRoot, administrationRoot, checkOnly: true });

        expect(result.writes).toContainEqual({ file: DATA_FILE, state: 'created' });
        expect(fs.existsSync(dataFile())).toBe(false);
    });

    /** @characterization */
    it('warns and removes the data of an earlier run when the Administration cannot be read', () => {
        setupExtensionTooling({ projectRoot, administrationRoot });
        writeAdminComponents(administrationRoot, [
            { name: 'sw-example-card', template: '' },
            { name: 'sw-example-card', folder: 'sw-example-card-copy', template: '' },
        ]);

        const result = setupExtensionTooling({ projectRoot, administrationRoot });

        expect(warningText(result)).toContain(
            'The public API data of the Administration could not be built, so `check --target` is not available:',
        );
        expect(result.staleFiles).toEqual([DATA_FILE]);
        expect(result.manifest.publicApi).toBeNull();
        expect(fs.existsSync(dataFile())).toBe(false);
    });
});
