/**
 * @sw-package framework
 *
 * Which codemods run and what they rewrite: dry run versus write,
 * targets, opt-in codemods, and source folders without lintable files.
 */

import fs from 'fs';
import path from 'path';
import { upgradeExtensions } from '../upgrade';
import { CodemodSelectionError } from '../upgrade-codemods';
import { cleanupTempProject, writeFile, writePluginsConfig } from '../test-helpers';
import { PLUGIN, SOURCE, commitAll, createUpgradeProject, readSource } from './fixtures';

jest.setTimeout(120_000);

describe('scripts/extensionTooling/upgrade codemods', () => {
    let projectRoot: string;
    let administrationRoot: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createUpgradeProject('sw-tooling-upgrade-codemods-'));
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
    });

    it('reports what each codemod would change without writing anything', async () => {
        const before = readSource(projectRoot, 'page/acme-list/acme-list.html.twig');

        const result = await upgradeExtensions({ projectRoot, administrationRoot });
        const [extension] = result.extensions;
        const report = (id: string) => extension.codemods.find((candidate) => candidate.codemod.id === id);

        expect(result.target).toBe('6.9');
        expect(result.exitCode).toBe(0);
        expect(report('mt-components')).toMatchObject({ changes: 1, files: 1 });
        expect(report('tc-translation')).toMatchObject({ changes: 1, files: 1 });
        expect(report('vite-8-glob')).toMatchObject({ changes: 1, files: 1 });
        expect(report('vite-8-glob')?.manual).toEqual([
            expect.objectContaining({ file: 'src/Resources/app/administration/src/main.js', line: 2 }),
        ]);
        expect(report('sfc-migration')).toMatchObject({ enabled: false, changes: 1 });
        expect(extension.changedFiles).toEqual([
            'src/Resources/app/administration/src/main.js',
            'src/Resources/app/administration/src/page/acme-list/acme-list.html.twig',
            'src/Resources/app/administration/src/page/acme-list/index.js',
        ]);
        expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toBe(before);
    });

    /** @characterization */
    it('names the place of every change, in a dry run and after writing', async () => {
        const changedSpots = async (write: boolean) => {
            const result = await upgradeExtensions({ projectRoot, administrationRoot, write });

            return result.extensions[0].codemods.find(({ codemod }) => codemod.id === 'tc-translation')?.changedSpots;
        };
        const spots = await changedSpots(false);

        expect(spots).toEqual([
            {
                file: 'src/Resources/app/administration/src/page/acme-list/index.js',
                line: 4,
                column: 25,
                message: expect.stringContaining('$tc') as string,
            },
        ]);
        await expect(changedSpots(true)).resolves.toEqual(spots);
    });

    /** @characterization */
    it('lists a spot that only appears in the rewritten code without a line in a dry run', async () => {
        writeFile(path.join(projectRoot, SOURCE, 'page/acme-list/acme-list.html.twig'), [
            '{% block acme_list %}',
            '<sw-checkbox-field value="active" />',
            '{% endblock %}',
        ]);
        commitAll(path.join(projectRoot, PLUGIN));

        const spots = async (write: boolean) => {
            const result = await upgradeExtensions({ projectRoot, administrationRoot, write });

            return result.extensions[0].codemods
                .flatMap(({ manual }) => manual)
                .filter(({ message }) => message.startsWith('[mt-checkbox]'));
        };
        const spot = {
            file: 'src/Resources/app/administration/src/page/acme-list/acme-list.html.twig',
            message: '[mt-checkbox] The "value" prop is deprecated. Use "v-model" instead.',
        };

        await expect(spots(false)).resolves.toEqual([{ ...spot, line: undefined, column: undefined }]);
        await expect(spots(true)).resolves.toEqual([
            { ...spot, line: expect.any(Number) as number, column: expect.any(Number) as number },
        ]);
    });

    it('counts a file once when several codemods change it', async () => {
        writeFile(path.join(projectRoot, SOURCE, 'page/acme-list/acme-list.html.twig'), [
            '{% block acme_list %}',
            '<sw-button :label="$tc(\'acme.list.save\')" />',
            '{% endblock %}',
        ]);
        commitAll(path.join(projectRoot, PLUGIN));

        const result = await upgradeExtensions({ projectRoot, administrationRoot, target: '6.8', write: true });

        expect(result.extensions[0].changedFiles).toContain(
            'src/Resources/app/administration/src/page/acme-list/acme-list.html.twig',
        );
        expect(result.extensions[0].changedFiles).toHaveLength(3);
        expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toContain(
            '<mt-button :label="$t(\'acme.list.save\')"',
        );
    });

    it('writes the fixes and keeps what needs a human for the report', async () => {
        const result = await upgradeExtensions({ projectRoot, administrationRoot, write: true });

        expect(result.exitCode).toBe(0);
        expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toContain('<mt-button');
        expect(readSource(projectRoot, 'page/acme-list/index.js')).toContain("this.$t('acme.list.title')");
        expect(readSource(projectRoot, 'main.js')).toContain(
            "import.meta.glob(['./page/**/*.js', '!./page/**/*.spec.js'], { eager: true })",
        );
        expect(readSource(projectRoot, 'main.js')).toContain("import.meta.glob('./**/@(index|main).js')");
        expect(result.extensions[0].codemods.find((report) => report.codemod.id === 'vite-8-glob')?.manual).toHaveLength(1);
        expect(fs.existsSync(path.join(projectRoot, SOURCE, 'component/acme-card/acme-card.vue'))).toBe(false);
    });

    it('converts components to SFCs only when the opt-in codemod is requested', async () => {
        await upgradeExtensions({ projectRoot, administrationRoot, write: true, optIns: ['sfc-migration'] });

        expect(fs.existsSync(path.join(projectRoot, SOURCE, 'component/acme-card/acme-card.vue'))).toBe(true);
        expect(fs.existsSync(path.join(projectRoot, SOURCE, 'component/acme-card/index.js'))).toBe(true);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23907
     */
    it('lists the registered components the SFC migration leaves alone as manual work', async () => {
        writeFile(path.join(projectRoot, SOURCE, 'component/acme-direct/index.js'), [
            "import template from './acme-direct.html.twig';",
            '',
            "Shopware.Component.register('acme-direct', {",
            '    template,',
            '});',
        ]);
        writeFile(path.join(projectRoot, SOURCE, 'component/acme-direct/acme-direct.html.twig'), [
            '{% block acme_direct %}',
            '<div class="acme-direct" />',
            '{% endblock %}',
        ]);
        writeFile(path.join(projectRoot, SOURCE, 'component/acme-child/index.js'), [
            "Shopware.Component.extend('acme-child', 'acme-direct', {",
            '    computed: {},',
            '});',
        ]);
        writeFile(path.join(projectRoot, SOURCE, 'init.js'), [
            "Shopware.Component.register('acme-inline', { template: '<div />' });",
            "Shopware.Component.override('sw-product-detail', {});",
        ]);

        const result = await upgradeExtensions({ projectRoot, administrationRoot, optIns: ['sfc-migration'] });
        const report = result.extensions[0].codemods.find((candidate) => candidate.codemod.id === 'sfc-migration');

        // acme-direct converts, acme-card is unregistered and gets a draft. Neither the page nothing
        // registers nor the override is listed.
        expect(report).toMatchObject({ enabled: true, changes: 2 });
        expect(report?.manual).toEqual([
            {
                file: 'src/Resources/app/administration/src/component/acme-card/acme-card.vue',
                message: 'Converted with TODO(sfc-migration) comments that need a review.',
            },
            {
                file: 'src/Resources/app/administration/src/component/acme-child',
                message:
                    "acme-child was not converted: Component.extend child of 'acme-direct' (inherits the parent template)",
            },
            {
                file: 'src/Resources/app/administration/src/init.js',
                line: 1,
                message: 'acme-inline was not converted (inline Component.register(...): not in an index.js or index.ts)',
            },
        ]);
    });

    it('applies only the codemods up to the target', async () => {
        await upgradeExtensions({ projectRoot, administrationRoot, target: '6.7', write: true });

        expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toContain('<mt-button');
        expect(readSource(projectRoot, 'page/acme-list/index.js')).toContain('this.$tc(');
    });

    it('does not fail the run when the SFC probe hits a component nobody asked to convert', async () => {
        writeFile(path.join(projectRoot, SOURCE, 'component/acme-broken/index.js'), [
            'export default {',
            '    render() {',
            '        return <div />;',
            '    },',
            '};',
        ]);

        const result = await upgradeExtensions({ projectRoot, administrationRoot });

        expect(result.exitCode).toBe(0);
        expect(result.extensions[0].errors).toEqual([]);
    });

    it('still runs the codemods when one source folder has nothing to lint', async () => {
        writeFile(path.join(projectRoot, PLUGIN, 'src/Snippets/Resources/app/administration/src/snippet/en.json'), ['{}']);
        writePluginsConfig(projectRoot, [
            {
                technicalName: 'AcmeUpgrade',
                basePath: `${PLUGIN}/src`,
                administrationPath: 'Resources/app/administration/src',
            },
            {
                technicalName: 'AcmeSnippets',
                basePath: `${PLUGIN}/src/Snippets`,
                administrationPath: 'Resources/app/administration/src',
            },
        ]);

        const result = await upgradeExtensions({ projectRoot, administrationRoot });
        const [extension] = result.extensions;

        expect(result.exitCode).toBe(0);
        expect(extension.errors).toEqual([]);
        expect(extension.codemods.find((report) => report.codemod.id === 'tc-translation')).toMatchObject({
            changes: 1,
        });
    });

    it('leaves a codemod out for the extension that provides what it marks', async () => {
        // A checkout folder named other than the plugin: the technical name decides.
        const agenticPlugin = 'custom/plugins/agentic-commerce';
        const override = [
            "Shopware.Component.override('sw-sales-channel-detail', {",
            '    methods: {',
            '        loadAgenticCommerceExportConfig() {},',
            '    },',
            '});',
        ];

        writeFile(path.join(projectRoot, SOURCE, 'extension/sw-sales-channel-detail/index.js'), override);
        writeFile(path.join(projectRoot, agenticPlugin, 'composer.json'), '{}\n');
        writeFile(
            path.join(
                projectRoot,
                agenticPlugin,
                'src/Resources/app/administration/src/extension/sw-sales-channel-detail/index.js',
            ),
            override,
        );
        writePluginsConfig(projectRoot, [
            {
                technicalName: 'AcmeUpgrade',
                basePath: `${PLUGIN}/src`,
                administrationPath: 'Resources/app/administration/src',
            },
            {
                technicalName: 'SwagAgenticCommerce',
                basePath: `${agenticPlugin}/src`,
                administrationPath: 'Resources/app/administration/src',
            },
        ]);

        const result = await upgradeExtensions({ projectRoot, administrationRoot });
        const agenticReport = (name: string) =>
            result.extensions
                .find((extension) => extension.name === name)
                ?.codemods.find((report) => report.codemod.id === 'agentic-commerce-ui');

        expect(result.exitCode).toBe(0);
        expect(agenticReport('AcmeUpgrade')).toMatchObject({ changes: 1 });
        expect(agenticReport('agentic-commerce')).toBeUndefined();
    });

    /** @characterization */
    it('leaves out the codemods that need a newer Shopware than the lowest version given', async () => {
        const template = path.join(projectRoot, SOURCE, 'page/acme-list/acme-list.html.twig');

        writeFile(template, ['{% block acme_list %}', '<sw-button />', '<sw-loader v-if="isLoading" />', '{% endblock %}']);
        commitAll(path.join(projectRoot, PLUGIN));

        const result = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            minVersion: '6.6.10.0',
            optIns: ['sfc-migration'],
            write: true,
        });
        const report = (id: string) => result.extensions[0].codemods.find((candidate) => candidate.codemod.id === id);
        const written = readSource(projectRoot, 'page/acme-list/acme-list.html.twig');

        expect(result.minVersion).toBe('6.6.10.0');
        expect(result.exitCode).toBe(0);
        expect(written).toContain('<mt-button');
        expect(written).toContain('<sw-loader v-if="isLoading" />');
        expect(report('mt-components')).toMatchObject({ enabled: true, changes: 1, tooNew: false });
        expect(report('mt-loader')).toMatchObject({ enabled: false, changes: 1, files: 1, tooNew: true });
        // Requested via --with, and still left out: 6.6 cannot register the components it writes.
        expect(report('sfc-migration')).toMatchObject({ enabled: false, tooNew: true });
        expect(fs.existsSync(path.join(projectRoot, SOURCE, 'component/acme-card/acme-card.vue'))).toBe(false);
        // The fixture has no sw-tabs, so nothing was left out.
        expect(report('mt-tabs')).toMatchObject({ enabled: false, changes: 0, tooNew: false });
        expect(result.extensions[0].changedFiles).toEqual([
            'src/Resources/app/administration/src/page/acme-list/acme-list.html.twig',
        ]);
    });

    /**
     * Meteor's `mt-switch` takes `v-model` since 6.7.0.0 and its `mt-checkbox` since 6.7.5.0, so a tag that is renamed
     * for an older version, or renamed without its props, loses its value.
     * @characterization
     */
    it.each([
        [
            '6.6.4.0',
            '<mt-text-field v-model="a"',
            '<sw-number-field v-model:value="b"',
            '<sw-switch-field v-model:value="c"',
        ],
        ['6.6.10.0', '<mt-text-field v-model="a"', '<mt-number-field v-model="b"', '<sw-switch-field v-model:value="c"'],
        ['6.7.0.0', '<mt-text-field v-model="a"', '<mt-number-field v-model="b"', '<mt-switch v-model="c"'],
    ])('converts only the components that %s runs, tag and props together', async (minVersion, text, number, toggle) => {
        writeFile(path.join(projectRoot, SOURCE, 'page/acme-list/acme-list.html.twig'), [
            '{% block acme_list %}',
            '<sw-text-field v-model:value="a" />',
            '<sw-number-field v-model:value="b" />',
            '<sw-switch-field v-model:value="c" no-margin-top />',
            '<sw-checkbox-field :label="d" />',
            '<sw-entity-listing :items="e" />',
            '{% endblock %}',
        ]);
        commitAll(path.join(projectRoot, PLUGIN));

        await upgradeExtensions({ projectRoot, administrationRoot, target: '6.7', minVersion, write: true });

        const written = readSource(projectRoot, 'page/acme-list/acme-list.html.twig');

        expect(written).toContain(text);
        expect(written).toContain(number);
        expect(written).toContain(toggle);
        expect(written).toContain('<sw-checkbox-field :label="d" />');
        expect(written).toContain('<sw-entity-listing :items="e" />');
    });

    /** @characterization */
    it('leaves nothing out when the lowest version runs every change', async () => {
        const result = await upgradeExtensions({ projectRoot, administrationRoot, minVersion: '6.8' });

        expect(result.extensions[0].codemods.filter((report) => report.tooNew)).toEqual([]);
        const notApplied = result.extensions[0].codemods.filter((report) => !report.enabled);

        expect(notApplied.map((report) => report.codemod.id)).toEqual(['sfc-migration']);
    });

    /** @characterization */
    it('rejects a lowest version that is no Shopware version', async () => {
        await expect(upgradeExtensions({ projectRoot, administrationRoot, minVersion: '^6.6' })).rejects.toThrow(
            new CodemodSelectionError('--min-version must be a Shopware version like "6.6.10.0", got "^6.6".'),
        );
    });

    it('rejects targets and opt-in codemods this Administration does not ship', async () => {
        await expect(upgradeExtensions({ projectRoot, administrationRoot, target: '7.0' })).rejects.toThrow(
            new CodemodSelectionError(
                'This Administration ships codemods up to 6.9. Update Shopware to get the codemods for 7.0, then run this again.',
            ),
        );
        await expect(upgradeExtensions({ projectRoot, administrationRoot, optIns: ['unknown'] })).rejects.toThrow(
            '--with names unknown codemod(s): unknown',
        );
        await expect(
            upgradeExtensions({ projectRoot, administrationRoot, target: '6.7', optIns: ['sfc-migration'] }),
        ).rejects.toThrow('--with=sfc-migration needs --target=6.8 or newer.');
    });
});
