/**
 * @sw-package framework
 *
 * Shared fixtures for the upgrade specs. `createUpgradeProject` builds a temp
 * project with the real codemod toolchain and one committed plugin whose
 * sources every shipped codemod has something to rewrite in.
 *
 * Not a spec file: no `.spec.ts` suffix, so Jest does not execute it.
 */

import fs from 'fs';
import path from 'path';
import { spawnSync } from 'child_process';
import {
    copyExtensionTooling,
    createSkeletonAdmin,
    createTempProject,
    realAdministrationRoot,
    writeFile,
    writePluginsConfig,
} from '../test-helpers';
import type { FixtureBundleDefinition } from '../test-helpers';
import { upgradeExtensions } from '../upgrade';
import type { CodemodReport, ExtensionUpgrade, UpgradeExtensionsOptions } from '../upgrade';

export const PLUGIN = 'custom/plugins/AcmeUpgrade';
export const SOURCE = `${PLUGIN}/src/Resources/app/administration/src`;

export interface UpgradeFixtureProject {
    projectRoot: string;
    administrationRoot: string;
}

function useRealToolchain(administrationRoot: string): void {
    copyExtensionTooling(administrationRoot);
    fs.rmSync(path.join(administrationRoot, 'node_modules'), { recursive: true, force: true });
    fs.symlinkSync(path.join(realAdministrationRoot, 'node_modules'), path.join(administrationRoot, 'node_modules'), 'dir');
}

export function writePlugin(projectRoot: string, pluginPath = PLUGIN): void {
    const source = `${pluginPath}/src/Resources/app/administration/src`;

    writeFile(path.join(projectRoot, pluginPath, 'composer.json'), '{}\n');
    writeFile(path.join(projectRoot, source, 'main.js'), [
        "const pages = import.meta.glob('./page/**/!(*.spec).js', { eager: true });",
        "const blocks = import.meta.glob('./**/@(index|main).js');",
        '',
        'export { pages, blocks };',
    ]);
    writeFile(path.join(projectRoot, source, 'page/acme-list/index.js'), [
        'export default {',
        '    computed: {',
        '        title() {',
        "            return this.$tc('acme.list.title');",
        '        },',
        '    },',
        '};',
    ]);
    writeFile(path.join(projectRoot, source, 'page/acme-list/acme-list.html.twig'), [
        '{% block acme_list %}',
        '<sw-button variant="primary">',
        "    {{ $t('acme.list.save') }}",
        '</sw-button>',
        '{% endblock %}',
    ]);
    writeFile(path.join(projectRoot, source, 'component/acme-card/index.js'), [
        "import template from './acme-card.html.twig';",
        '',
        'export default {',
        '    template,',
        '    props: {',
        '        title: { type: String, required: true },',
        '    },',
        '};',
    ]);
    writeFile(path.join(projectRoot, source, 'component/acme-card/acme-card.html.twig'), [
        '{% block acme_card %}',
        '<div class="acme-card">{{ title }}</div>',
        '{% endblock %}',
    ]);
}

/** The index.js of an override of `component` that only brings its own `<component>.html.twig` beside it. */
export function templateOverride(component: string): string[] {
    return [
        `import template from './${component}.html.twig';`,
        '',
        `Shopware.Component.override('${component}', {`,
        '    template,',
        '});',
    ];
}

/** A var/plugins.json entry whose Administration sources sit in `Resources/app/administration/src` of `basePath`. */
export function bundle(technicalName: string, basePath: string): FixtureBundleDefinition {
    return { technicalName, basePath, administrationPath: 'Resources/app/administration/src' };
}

/** Writes the files, given by path below `directory` of the project. */
export function writeFiles(projectRoot: string, directory: string, files: Record<string, string[] | string>): void {
    Object.entries(files).forEach(([file, content]) => writeFile(path.join(projectRoot, directory, file), content));
}

export function readSource(projectRoot: string, file: string): string {
    return fs.readFileSync(path.join(projectRoot, SOURCE, file), 'utf8');
}

export function commitAll(directory: string): void {
    const git = (...args: string[]) =>
        spawnSync(
            'git',
            [
                '-c',
                'user.name=Test',
                '-c',
                'user.email=test@example.com',
                ...args,
            ],
            { cwd: directory },
        );

    git('init', '-q');
    git('add', '-A');
    git('commit', '-qm', 'initial');
}

export function createUpgradeProject(prefix: string): UpgradeFixtureProject {
    const projectRoot = createTempProject(prefix);
    const administrationRoot = createSkeletonAdmin(projectRoot);

    useRealToolchain(administrationRoot);
    writePlugin(projectRoot);
    writePluginsConfig(projectRoot, [bundle('AcmeUpgrade', `${PLUGIN}/src`)]);
    commitAll(path.join(projectRoot, PLUGIN));

    return { projectRoot, administrationRoot };
}

/** Upgrades the project and returns the result of its first extension. */
export async function upgradeFirstExtension(
    project: UpgradeFixtureProject,
    options: Partial<UpgradeExtensionsOptions> = {},
): Promise<ExtensionUpgrade> {
    const { extensions } = await upgradeExtensions({ ...project, ...options });

    return extensions[0];
}

/** The report of one codemod; throws for an id the run has no report for. */
export function codemodReport(extension: ExtensionUpgrade, id: string): CodemodReport {
    const found = extension.codemods.find((candidate) => candidate.codemod.id === id);

    if (!found) {
        throw new Error(`No report for ${id}`);
    }

    return found;
}

/** The spots a codemod lists as manual work, as `<file below baseFolder>:<line>`, sorted. */
export function manualSpots(extension: ExtensionUpgrade, id: string, baseFolder: string): string[] {
    return codemodReport(extension, id)
        .manual.map(({ file, line }) => `${file.replace(baseFolder, '')}:${line}`)
        .sort();
}

/**
 * Expects the codemod comment of `id` at a `<file>:<line>` spot: scripts report the marked line,
 * templates the line of the codemod comment above it, so the line and the one above it are searched.
 */
export function expectCodemodComment(read: (file: string) => string, spot: string, id: string): void {
    const [file, line] = spot.split(':');
    const marked = read(file)
        .split('\n')
        .slice(Math.max(Number(line) - 2, 0), Number(line));

    expect(marked.join('\n')).toContain(`TODO Codemod(6.8, ${id}): `);
}
