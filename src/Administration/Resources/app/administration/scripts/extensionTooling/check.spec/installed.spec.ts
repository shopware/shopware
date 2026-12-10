/**
 * @sw-package framework
 *
 * `check` against the installed Administration: a block that no flag state of the overridden core component has is
 * a warning that never fails the run, and the ESLint output shows it. A fake Administration has one component, two
 * fake plugins override it, and one of them overrides a block that the other adds.
 */

import path from 'path';
import { checkExtensions } from '../check';
import type { CheckExtensionsResult } from '../check-types';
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

const RULE = 'sw-deprecation-rules/no-unknown-public-api';

describe('scripts/extensionTooling/check against the installed Administration', () => {
    let projectRoot: string;
    let administrationRoot: string;

    function sourceOf(plugin: string): string {
        return `custom/plugins/${plugin}/src/Resources/app/administration/src`;
    }

    function bundle(plugin: string) {
        return {
            technicalName: plugin,
            basePath: `custom/plugins/${plugin}/src`,
            administrationPath: 'Resources/app/administration/src',
        };
    }

    function writeOverride(plugin: string, template: string[]): void {
        writeFile(path.join(projectRoot, `custom/plugins/${plugin}/composer.json`), '{}\n');
        writeFile(path.join(projectRoot, sourceOf(plugin), 'main.js'), [
            "Shopware.Component.override('sw-example-card', () => import('./extension/sw-example-card'));",
        ]);
        writeFile(path.join(projectRoot, sourceOf(plugin), 'extension/sw-example-card/index.js'), [
            "import template from './sw-example-card.html.twig';",
            'export default { template };',
        ]);
        writeFile(path.join(projectRoot, sourceOf(plugin), 'extension/sw-example-card/sw-example-card.html.twig'), template);
    }

    function report(check: CheckExtensionsResult): string {
        return stripAnsi(renderCheckReport(check));
    }

    function extensionReport(check: CheckExtensionsResult, plugin: string): string {
        const printed = report(check);
        const start = printed.indexOf(`\n  ${plugin}`);
        const next = printed.indexOf('\n  Acme', start + 1);

        return printed.slice(start, next === -1 ? printed.indexOf('\n  ─') : next);
    }

    beforeEach(() => {
        projectRoot = createTempProject('sw-tooling-check-installed-');
        administrationRoot = createSkeletonAdmin(projectRoot);
        writeFile(path.join(administrationRoot, 'src', 'entity-schema-definition.d.ts'), syntheticEntitySchema);
        copyRealTooling(administrationRoot);
        linkRealToolchain(administrationRoot);
        writeAdminComponents(administrationRoot, [
            {
                name: 'sw-example-card',
                template: [
                    '{% block sw_example_card %}',
                    '{% block sw_example_card_body %}{% endblock %}',
                    '{% endblock %}',
                ].join('\n'),
            },
        ]);
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
    });

    /** @characterization */
    it('prints a block that the overridden component does not have, as a warning that does not fail the run', async () => {
        writeOverride('AcmeCard', ['{% block sw_example_card_gone %}', '    <p>Acme</p>', '{% endblock %}']);
        writePluginsConfig(projectRoot, [
            bundle('AcmeCard'),
        ]);

        const check = await checkExtensions({ projectRoot, administrationRoot });
        const printed = report(check);

        expect(check.exitCode).toBe(0);
        expect(check.results[0].eslint).toMatchObject({ status: 'passed', newFindings: 0 });
        expect(printed).toContain('src/extension/sw-example-card/sw-example-card.html.twig');
        expect(printed).toMatch(/\d+:1 +warning +Block sw_example_card_gone not found in sw-example-card/);
        expect(printed).toContain(RULE);
        expect(printed).toContain('    Installed Administration: 1 use(s) not found or private.');
    }, 60000);

    /** @characterization */
    it('prints the output of today for a plugin whose uses the installed Administration has', async () => {
        writeOverride('AcmeCard', ['{% block sw_example_card_body %}', '    {% parent %}', '{% endblock %}']);
        writePluginsConfig(projectRoot, [
            bundle('AcmeCard'),
        ]);

        const check = await checkExtensions({ projectRoot, administrationRoot });
        const printed = report(check);

        expect(check.exitCode).toBe(0);
        expect(check.results[0].eslint).toMatchObject({ status: 'passed', findings: 0 });
        expect(printed).not.toContain(RULE);
        expect(printed).not.toContain('Installed Administration');
    }, 60000);

    /**
     * @characterization
     * The known false alarm: the check only knows the blocks of the core, so a block that another plugin adds to the
     * same component is "not found". It stays a warning, which is why the check never fails a run.
     */
    it('warns about a block that another plugin adds to the component it overrides', async () => {
        writeOverride('AcmeExtra', [
            '{% block sw_example_card_body %}',
            '    {% parent %}',
            '    {% block acme_extra_note %}<p>Extra</p>{% endblock %}',
            '{% endblock %}',
        ]);
        writeOverride('AcmeNote', ['{% block acme_extra_note %}', '    <p>Note</p>', '{% endblock %}']);
        writePluginsConfig(projectRoot, [
            bundle('AcmeExtra'),
            bundle('AcmeNote'),
        ]);

        const check = await checkExtensions({ projectRoot, administrationRoot });

        expect(check.exitCode).toBe(0);
        expect(extensionReport(check, 'AcmeExtra')).not.toContain(RULE);
        expect(extensionReport(check, 'AcmeNote')).toMatch(/warning +Block acme_extra_note not found in sw-example-card/);
        expect(extensionReport(check, 'AcmeNote')).toContain('    Installed Administration: 1 use(s) not found or private.');
    }, 60000);

    it('prints the hint on a private component unless the extension config hides the private hints', async () => {
        writeFile(path.join(administrationRoot, 'src/module/sw-example/component/sw-example-card/index.js'), [
            "import template from './sw-example-card.html.twig';",
            '/** @private */',
            'export default { template };',
        ]);
        writeOverride('AcmeLoud', ['{% block sw_example_card_body %}', '    {% parent %}', '{% endblock %}']);
        writeOverride('AcmeQuiet', ['{% block sw_example_card_body %}', '    {% parent %}', '{% endblock %}']);
        writeOverride('AcmeGone', ['{% block sw_example_card_gone %}', '    <p>Acme</p>', '{% endblock %}']);
        ['AcmeQuiet', 'AcmeGone'].forEach((plugin) => {
            const adminDir = path.join(projectRoot, `custom/plugins/${plugin}/src/Resources/app/administration`);
            const factory = path.relative(adminDir, path.join(administrationRoot, 'extension-tooling/eslint.mjs'));

            writeFile(path.join(adminDir, 'eslint.config.mjs'), [
                `import { shopwareAdminExtension } from '${factory}';`,
                'export default shopwareAdminExtension({ tsconfigRootDir: import.meta.dirname, publicApiPrivateHints: false });',
            ]);
        });
        writePluginsConfig(projectRoot, [
            bundle('AcmeLoud'),
            bundle('AcmeQuiet'),
            bundle('AcmeGone'),
        ]);

        const check = await checkExtensions({ projectRoot, administrationRoot });

        expect(check.exitCode).toBe(0);
        expect(extensionReport(check, 'AcmeLoud')).toMatch(
            /warning +Private API, no compatibility promise: Component sw-example-card is private/,
        );
        expect(extensionReport(check, 'AcmeLoud')).toContain('    Installed Administration: 2 use(s) not found or private.');
        expect(extensionReport(check, 'AcmeQuiet')).not.toContain(RULE);
        expect(extensionReport(check, 'AcmeQuiet')).not.toContain('Installed Administration');
        expect(extensionReport(check, 'AcmeGone')).not.toContain('is private');
        expect(extensionReport(check, 'AcmeGone')).toMatch(
            /warning +Block sw_example_card_gone not found in sw-example-card/,
        );
        expect(extensionReport(check, 'AcmeGone')).toContain('    Installed Administration: 1 use(s) not found or private.');
    }, 60000);
});
