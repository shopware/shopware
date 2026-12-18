/**
 * @sw-package framework
 *
 * `check --target`: the uses of a plugin that the next major removes or
 * changes, as warnings that never fail the run, and a verdict line per
 * extension. A fake Administration has one block that only exists without the
 * major flag, a fake plugin overrides it.
 */

import path from 'path';
import { checkExtensions } from '../check';
import type { CheckExtensionsResult } from '../check-types';
import { createFlagContext } from '../../generate-public-api/model/flag-states';
import { currentSnapshotOptions } from '../../generate-public-api/source/checkout';
import { stripAnsi } from '../report.spec/helpers';
import { renderCheckReport } from '../report-check';
import {
    cleanupTempProject,
    copyRealTooling,
    createSkeletonAdmin,
    createTempProject,
    linkRealToolchain,
    syntheticEntitySchema,
    writeAdminComponents,
    writeFile,
    writePluginsConfig,
} from '../test-helpers';

const { majorFlag, majorVersion } = createFlagContext(currentSnapshotOptions());
const TARGET = majorVersion.slice(1, -2);
const PLUGIN_SOURCE = 'custom/plugins/AcmeCard/src/Resources/app/administration/src';
const LEGACY_BLOCK = 'sw_example_card_legacy';
const LEGACY_ADMIN = 'custom/plugins/AcmeCard/src/Legacy/Resources/app/administration';

describe('scripts/extensionTooling/check --target', () => {
    let projectRoot: string;
    let administrationRoot: string;

    function writePlugin(block: string): void {
        writeFile(path.join(projectRoot, 'custom/plugins/AcmeCard/composer.json'), '{}\n');
        writeFile(path.join(projectRoot, PLUGIN_SOURCE, 'main.js'), [
            "Shopware.Component.override('sw-example-card', () => import('./extension/acme-card'));",
        ]);
        writeFile(path.join(projectRoot, PLUGIN_SOURCE, 'extension/acme-card/index.js'), [
            "import template from './acme-card.html.twig';",
            'export default { template };',
        ]);
        writeFile(path.join(projectRoot, PLUGIN_SOURCE, 'extension/acme-card/acme-card.html.twig'), [
            `{% block ${block} %}`,
            '    <p>Acme</p>',
            '{% endblock %}',
        ]);
    }

    function report(check: CheckExtensionsResult): string {
        return stripAnsi(renderCheckReport(check));
    }

    beforeEach(() => {
        projectRoot = createTempProject('sw-tooling-check-target-');
        administrationRoot = createSkeletonAdmin(projectRoot);
        writeFile(path.join(administrationRoot, 'src', 'entity-schema-definition.d.ts'), syntheticEntitySchema);
        copyRealTooling(administrationRoot);
        linkRealToolchain(administrationRoot);
        writeAdminComponents(administrationRoot, [
            {
                name: 'sw-example-card',
                template: [
                    '{% block sw_example_card %}',
                    `<div v-if="!feature.isActive('${majorFlag}')">{% block ${LEGACY_BLOCK} %}{% endblock %}</div>`,
                    '{% block sw_example_card_body %}{% endblock %}',
                    '{% endblock %}',
                ].join('\n'),
            },
        ]);
        writePluginsConfig(projectRoot, [
            {
                technicalName: 'AcmeCard',
                basePath: 'custom/plugins/AcmeCard/src',
                administrationPath: 'Resources/app/administration/src',
            },
        ]);
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
    });

    /** @characterization */
    it('prints a use that the next major removes with its place, as a warning that does not fail the run', async () => {
        writePlugin(LEGACY_BLOCK);

        const check = await checkExtensions({ projectRoot, administrationRoot, target: TARGET });
        const printed = report(check);

        expect(check.exitCode).toBe(0);
        expect(check.apiTarget).toBe(TARGET);
        expect(check.results[0].eslint).toMatchObject({ status: 'passed', newFindings: 0 });
        expect(printed).toContain('src/extension/acme-card/acme-card.html.twig');
        expect(printed).toMatch(new RegExp(`\\d+:1  warning  Block ${LEGACY_BLOCK} of sw-example-card: The block is gone`));
        expect(printed).toContain('sw-deprecation-rules/no-removed-public-api');
        expect(printed).toContain(
            `    ${TARGET}: 1 use(s) removed or changed. Automatic fixes: composer admin:upgrade-extensions`,
        );
    }, 60000);

    /** @characterization */
    it('prints the output of today without --target', async () => {
        writePlugin(LEGACY_BLOCK);

        const check = await checkExtensions({ projectRoot, administrationRoot });
        const printed = report(check);

        expect(check.exitCode).toBe(0);
        expect(check.apiTarget).toBeUndefined();
        expect(check.results[0].eslint).toMatchObject({ status: 'passed', findings: 0 });
        expect(printed).not.toContain('no-removed-public-api');
        expect(printed).not.toContain(`${TARGET}:`);
    }, 60000);

    /** @characterization */
    it('says ok for a plugin that uses nothing the next major changes', async () => {
        writePlugin('sw_example_card_body');

        const check = await checkExtensions({ projectRoot, administrationRoot, target: `v${TARGET}` });

        expect(check.exitCode).toBe(0);
        expect(report(check)).toContain(`    ${TARGET}: ok`);
    }, 60000);

    /**
     * With a target whose own ESLint config was skipped, the verdict said ESLint did not run and the uses it found
     * in the other targets were not printed.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24073
     */
    it('prints the uses of the checked targets as a partial verdict when ESLint skipped another target', async () => {
        writePlugin(LEGACY_BLOCK);
        writeFile(path.join(projectRoot, LEGACY_ADMIN, 'src/main.js'), ['export {};']);
        writeFile(path.join(projectRoot, LEGACY_ADMIN, 'eslint.config.mjs'), ['export default [{ rules: {} }];']);
        writePluginsConfig(projectRoot, [
            {
                technicalName: 'AcmeCard',
                basePath: 'custom/plugins/AcmeCard/src',
                administrationPath: 'Resources/app/administration/src',
            },
            {
                technicalName: 'AcmeCardLegacy',
                basePath: 'custom/plugins/AcmeCard/src/Legacy',
                administrationPath: 'Resources/app/administration/src',
            },
        ]);

        const printed = report(await checkExtensions({ projectRoot, administrationRoot, target: TARGET }));

        expect(printed).toMatch(new RegExp(`\\d+:1  warning  Block ${LEGACY_BLOCK} of sw-example-card: The block is gone`));
        expect(printed).toContain(
            `    ${TARGET}: 1 use(s) removed or changed (partial: 1 target(s) skipped). ` +
                'Automatic fixes: composer admin:upgrade-extensions',
        );
    }, 60000);

    /** @characterization */
    it('accepts only the next major of the installed Administration', async () => {
        writePlugin(LEGACY_BLOCK);

        const check = await checkExtensions({ projectRoot, administrationRoot, target: '6.7' });

        expect(check.exitCode).toBe(2);
        expect(check.results).toEqual([]);
        expect(check.fatalDiagnostics).toEqual([
            `--target accepts only the next major of the installed Administration, ${TARGET}. Got "6.7".`,
        ]);
    }, 60000);

    /** @characterization */
    it('runs nothing when setup could not build the public API data', async () => {
        writePlugin(LEGACY_BLOCK);
        writeAdminComponents(administrationRoot, [
            { name: 'sw-example-card', template: '' },
            { name: 'sw-example-card', folder: 'sw-example-card-copy', template: '' },
        ]);

        const check = await checkExtensions({ projectRoot, administrationRoot, target: TARGET });

        expect(check.exitCode).toBe(2);
        expect(check.results).toEqual([]);
        expect(check.fatalDiagnostics).toEqual([
            '--target needs the public API data of the Administration, which setup could not build (see the warning).',
        ]);
    }, 60000);
});
