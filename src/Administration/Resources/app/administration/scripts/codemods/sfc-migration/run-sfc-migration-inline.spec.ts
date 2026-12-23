/**
 * @sw-package framework
 */

/**
 * Extensions mostly register a component with its options inline, `Component.register('name', { … })`
 * in the component's own index.js, where the Administration loads them lazily. The runner converts
 * such a component like a lazily registered one. Replacing its entry point turns the call into a lazy
 * registration of the SFC, which is only done while nothing else in the file has to run at plugin boot.
 */

import * as fs from 'fs';
import * as path from 'path';
import { spawnSync } from 'child_process';
import { runMigration, type MigrationResult } from './run-sfc-migration';
import { makeRoot, manifest, writeFile } from './spec-helpers';

const NAME = 'swag-direct';

describe('scripts/codemods/sfc-migration/run-sfc-migration inline registrations', () => {
    let tmpDir: string;

    const indexPath = (name = NAME): string => path.join(tmpDir, 'component', name, 'index.js');

    /** One component registered inline in its own index.js, after the given module-level lines. */
    const writeInlineComponent = (prelude: string[] = [], name = NAME, call = `Component.register('${name}', {`): void => {
        writeFile(
            tmpDir,
            `component/${name}/index.js`,
            [
                `import template from './${name}.html.twig';`,
                ...prelude,
                '',
                call,
                '    template,',
                '',
                '    data() {',
                "        return { label: 'x' };",
                '    },',
                '});',
                '',
            ].join('\n'),
        );
        writeFile(
            tmpDir,
            `component/${name}/${name}.html.twig`,
            `{% block ${name.replace(/-/g, '_')} %}\n    <p>{{ label }}</p>\n{% endblock %}\n`,
        );
    };

    const reportOf = (result: MigrationResult, name = NAME): MigrationResult['reports'][number] | undefined =>
        result.reports.find((entry) => entry.name === name);

    beforeEach(() => {
        tmpDir = makeRoot('sfc-inline-');
    });

    afterEach(() => {
        fs.rmSync(tmpDir, { recursive: true, force: true });
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23907
     */
    it('reports an inline registration as a registered component and writes nothing in a dry run', async () => {
        writeInlineComponent(["import './swag-direct.scss';", '', 'const { Component } = Shopware;']);
        const before = manifest(tmpDir);

        const result = await runMigration(tmpDir);

        expect(result.reports).toEqual([
            {
                name: NAME,
                dir: path.join(tmpDir, 'component', NAME),
                outcome: 'full',
                registration: 'register',
                reasons: [],
            },
        ]);
        expect(manifest(tmpDir)).toEqual(before);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23907
     */
    it('writes a draft and keeps the inline registration without the replacement option', async () => {
        writeInlineComponent();
        const index = fs.readFileSync(indexPath(), 'utf8');

        const result = await runMigration(tmpDir, { write: true });

        expect(reportOf(result)).toMatchObject({ outcome: 'full', reasons: [] });
        expect(fs.existsSync(path.join(tmpDir, 'component', NAME, `${NAME}.vue`))).toBe(true);
        expect(fs.readFileSync(indexPath(), 'utf8')).toBe(index);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23907
     */
    it('replaces the inline registration with a lazy one and moves the module code into the SFC', async () => {
        writeInlineComponent([
            "import './swag-direct.scss';",
            '',
            '/**',
            ' * @sw-package checkout',
            ' */',
            'const { Component } = Shopware;',
        ]);

        const result = await runMigration(tmpDir, { write: true, replaceOriginals: true });
        const sfc = fs.readFileSync(path.join(tmpDir, 'component', NAME, `${NAME}.vue`), 'utf8');

        expect(reportOf(result)).toMatchObject({
            outcome: 'full',
            reasons: [`index.js replaced; ${NAME}.html.twig retained`],
        });
        expect(fs.readFileSync(indexPath(), 'utf8')).toBe(
            [
                '/**',
                ' * @sw-package checkout',
                ' */',
                `Shopware.Component.register('${NAME}', () => import('./${NAME}.vue'));`,
                '',
            ].join('\n'),
        );
        expect(sfc).toContain("<script data-sfc-migration-module>\nimport './swag-direct.scss';");
        expect(sfc).toContain('const { Component } = Shopware;');
        expect(sfc).not.toContain('Component.register(');
        expect(fs.existsSync(path.join(tmpDir, 'component', NAME, `${NAME}.html.twig`))).toBe(true);

        // The lazy registration loads a file, not a component directory, so it is never rediscovered.
        expect((await runMigration(tmpDir)).reports).toEqual([]);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23907
     */
    it('converts an inline registration to the same SFC as the lazily registered component', async () => {
        const prelude = [
            `import template from './${NAME}.html.twig';`,
            `import './${NAME}.scss';`,
            '',
            'function clamp(value) {',
            '    return Math.max(0, value);',
            '}',
            '',
        ];
        const options = [
            '    template,',
            '',
            '    props: {',
            '        label: { type: String, required: true },',
            '    },',
            '',
            '    data() {',
            '        return { count: 0 };',
            '    },',
            '',
            '    computed: {',
            '        title() {',
            '            return `${this.label} (${this.count})`;',
            '        },',
            '    },',
            '',
            '    watch: {',
            '        label() {',
            '            this.count = 0;',
            '        },',
            '    },',
            '',
            '    created() {',
            '        this.count = clamp(this.count);',
            '    },',
            '',
            '    methods: {',
            '        increment() {',
            '            this.count += 1;',
            '        },',
            '    },',
        ];
        const migrate = async (root: string, index: string[], main?: string) => {
            writeFile(root, `component/${NAME}/index.js`, [...prelude, ...index, ''].join('\n'));
            writeFile(
                root,
                `component/${NAME}/${NAME}.html.twig`,
                '{% block swag_direct %}\n    <button @click="increment">{{ title }}</button>\n{% endblock %}\n',
            );
            if (main !== undefined) {
                writeFile(root, 'main.js', main);
            }

            const result = await runMigration(root, { write: true });

            return {
                report: reportOf(result),
                sfc: fs.readFileSync(path.join(root, 'component', NAME, `${NAME}.vue`), 'utf8'),
            };
        };

        const lazy = await migrate(
            path.join(tmpDir, 'lazy'),
            ['export default {', ...options, '};'],
            `Shopware.Component.register('${NAME}', () => import('./component/${NAME}'));\n`,
        );
        const inline = await migrate(path.join(tmpDir, 'inline'), [
            `Shopware.Component.register('${NAME}', {`,
            ...options,
            '});',
        ]);

        expect(lazy.report).toMatchObject({ outcome: 'full', registration: 'register', reasons: [] });
        expect(inline.report).toMatchObject({ outcome: 'full', registration: 'register', reasons: [] });
        expect(inline.sfc).toBe(lazy.sfc);
    });

    /** @characterization */
    it('keeps the entry point of a file that runs more than the registration at plugin boot', async () => {
        writeInlineComponent(["import './store';"]);
        writeFile(tmpDir, `component/${NAME}/store.js`, 'Shopware.State.registerModule("swagDirect", {});\n');
        const index = fs.readFileSync(indexPath(), 'utf8');

        const result = await runMigration(tmpDir, { write: true, replaceOriginals: true });

        expect(reportOf(result)).toMatchObject({
            outcome: 'partial',
            registration: 'register',
            reasons: ["index.js imports './store' for its side effects at plugin boot — draft only, index.js and twig kept"],
        });
        expect(fs.existsSync(path.join(tmpDir, 'component', NAME, `${NAME}.vue`))).toBe(true);
        expect(fs.readFileSync(indexPath(), 'utf8')).toBe(index);
    });

    /** @characterization */
    it('keeps the entry point of a file that registers a store in a declaration', async () => {
        writeInlineComponent(["const store = Shopware.Store.register({ id: 'swagDirect', state: () => ({}) });"]);
        const index = fs.readFileSync(indexPath(), 'utf8');

        const result = await runMigration(tmpDir, { write: true, replaceOriginals: true });

        expect(reportOf(result)).toMatchObject({
            outcome: 'partial',
            registration: 'register',
            reasons: ['index.js runs code besides the registration at plugin boot — draft only, index.js and twig kept'],
        });
        expect(fs.readFileSync(indexPath(), 'utf8')).toBe(index);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23907
     */
    it('skips an inline extend child like a lazily registered one', async () => {
        writeInlineComponent([], 'swag-child', "Shopware.Component.extend('swag-child', 'swag-direct', {");

        const result = await runMigration(tmpDir, { write: true, replaceOriginals: true });

        expect(reportOf(result, 'swag-child')).toMatchObject({
            outcome: 'skipped',
            registration: 'extend',
            reasons: ["Component.extend child of 'swag-direct' (inherits the parent template)"],
        });
        expect(fs.existsSync(path.join(tmpDir, 'component', 'swag-child', 'swag-child.vue'))).toBe(false);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/23907
     */
    it('lists inline registrations that own no component directory', () => {
        writeFile(
            tmpDir,
            'main.js',
            [
                "import './component/swag-direct';",
                '',
                "Shopware.Component.register('swag-in-main', {",
                "    template: '<div />',",
                '});',
                "Shopware.Component.override('sw-product-detail', {});",
                '',
            ].join('\n'),
        );

        const cli = spawnSync(
            process.execPath,
            [
                '-r',
                'ts-node/register/transpile-only',
                path.join(__dirname, 'run-sfc-migration.ts'),
                tmpDir,
            ],
            { cwd: process.cwd(), encoding: 'utf8' },
        );

        expect(cli.status).toBe(0);
        expect(cli.stdout).toContain('1 inline Component.override(...) configs found (reported only, not migratable)');
        expect(cli.stdout).toMatch(
            /1 inline Component\.register\/extend\(\.\.\.\) configs own no component directory[^\n]*\n {2}register +swag-in-main +main\.js:3 {2}not in an index\.js or index\.ts\n/,
        );
    }, 120000);
});
