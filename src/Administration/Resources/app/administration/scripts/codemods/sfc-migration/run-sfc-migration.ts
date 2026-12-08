/**
 * @sw-package framework
 */

/**
 * SFC migration codemod CLI: converts Options API components (`index.js` + `*.html.twig`) into native setup
 * SFCs (`<component-name>.vue` with `swDefinePublic`). See README.md for the CLI contract and the write rules.
 *
 * Per component: scan (component-source-model.ts) → decide whether it is a candidate → convert
 * (convert-component.ts) → write. Only a plain `Component.register` may replace its entry point: an extend
 * child renders against its parent's bindings and an override patches another component's markup, so neither
 * stands on its own as a base SFC; an unregistered directory could be either, so it gets a draft only.
 */

import * as fs from 'fs';
import * as path from 'path';
import { spawnSync } from 'child_process';
import { errorText, findDefaultExport, parseModule } from './ast';
import { convertComponent, type ConvertResult, type Outcome } from './convert-component';
import {
    collectComponentSourceIndex,
    isContained,
    type ComponentSource,
    type ComponentSourceIndex,
    type InlineOverride,
    type RegistrationKind,
    type RegistrationReference,
    type SourceDiagnostic,
    type TemplateBinding,
} from './component-source-model';

type ComponentReport = {
    name: string;
    dir: string;
    outcome: Outcome;
    registration: RegistrationKind | 'unregistered' | 'ambiguous';
    reasons: string[];
};

type MigrationResult = {
    reports: ComponentReport[];
    stats: Record<Outcome, number>;
    inlineOverrides: InlineOverride[];
    diagnostics?: SourceDiagnostic[];
};

const KNOWN_FLAGS = ['--write', '--replace-originals'];
const KEBAB_NAME = /^[a-z][a-z0-9]*(-[a-z0-9]+)+$/;
const ADMIN_SRC = path.resolve(__dirname, '../../../src');
const COMPONENT_CLASSES: ComponentReport['registration'][] = [
    'register',
    'extend',
    'override',
    'unregistered',
    'ambiguous',
];

const SW_PACKAGE = /@sw-package\s+(\S+)/;
const PUBLIC_ANNOTATION = /@public\b/;

/**
 * The component's own docblock, where its visibility annotation lives. Reading the whole file instead would
 * pick up the `@public` of a prop's or method's JSDoc and declare a `@private` component public.
 */
function exportDocblock(originalSource: string): string {
    try {
        return (findDefaultExport(parseModule(originalSource))?.leadingComments ?? [])
            .map((comment) => comment.value)
            .join('\n');
    } catch {
        return '';
    }
}

function buildIndexShim(originalSource: string, componentName: string): string {
    const sourceDocblock = exportDocblock(originalSource);
    // `@sw-package` may also sit in a file-level docblock above the imports. Visibility may not: a component
    // without its own `@public` is private, which private-feature-declarations requires on the re-export.
    const packageMatch = sourceDocblock.match(SW_PACKAGE) ?? originalSource.match(SW_PACKAGE);
    const visibility = PUBLIC_ANNOTATION.test(sourceDocblock) ? '@public' : '@private';
    const docblock = [
        '/**',
        ...(packageMatch ? [` * @sw-package ${packageMatch[1]}`, ' *'] : []),
        ` * ${visibility}`,
        ' */',
    ].join('\n');

    return `${docblock}\nexport { default } from './${componentName}.vue';\n`;
}

/** What an existing `<name>.vue` means. A finished migration never gets here: its index.js is only a re-export. */
function describeExistingSfc(vuePath: string, name: string): string {
    const existing = fs.readFileSync(vuePath, 'utf8');

    if (existing.includes('TODO(sfc-migration)')) {
        return `draft from a previous run: ${name}.vue still has TODO(sfc-migration) markers`;
    }

    if (existing.includes('swDefinePublic(')) {
        return `half-migrated: ${name}.vue exists but index.js still holds the component config`;
    }

    return `a ${name}.vue that this codemod did not generate already exists`;
}

/**
 * Writes the validated draft, and with `--replace-originals` also replaces index.js with a re-export; Twig is
 * never deleted. `--write` needs a clean working tree, so `git checkout . && git clean -f` undoes a partial run.
 */
function writeComponent(input: {
    sfc: string;
    full: boolean;
    replaceOriginals: boolean;
    vuePath: string;
    indexFile: string;
    jsSource: string;
    name: string;
}): { ok: boolean; reasons: string[] } {
    try {
        fs.writeFileSync(input.vuePath, input.sfc);

        if (input.full && input.replaceOriginals) {
            fs.writeFileSync(input.indexFile, buildIndexShim(input.jsSource, input.name));

            return { ok: true, reasons: [`index.js replaced; ${input.name}.html.twig retained`] };
        }

        return { ok: true, reasons: [] };
    } catch (error) {
        return { ok: false, reasons: [`write failed: ${errorText(error)} (originals unchanged)`] };
    }
}

/**
 * Uncommitted work under the target would be indistinguishable from what this run writes, so `--write` refuses
 * it. Outside a git work tree there is nothing to protect.
 */
function findDirtyPaths(targetDir: string): string[] {
    const status = spawnSync(
        'git',
        [
            'status',
            '--porcelain',
            '--',
            targetDir,
        ],
        {
            cwd: targetDir,
            encoding: 'utf8',
        },
    );

    if (status.status !== 0) {
        return [];
    }

    return status.stdout.split('\n').filter((line) => line.trim() !== '');
}

/**
 * Why a component is skipped before conversion, most decisive first, or null for a conversion candidate.
 * The registration kind outranks the file layout: whether the template stands on its own depends on it, and
 * the validation gate cannot see it because the template compiler accepts the references it leaves undeclared.
 */
function skipReasons(
    index: ComponentSourceIndex,
    component: ComponentSource,
    registrations: RegistrationReference[],
    name: string,
    dirName: string,
): string[] | null {
    const registration = registrations.length === 1 ? registrations[0] : undefined;
    const templateDiagnostics = component.diagnostics.filter((diagnostic) => diagnostic.isTemplateBinding);

    if (registration?.kind === 'extend') {
        return [
            registration.parent
                ? `Component.extend child of '${registration.parent}' (inherits the parent template)`
                : 'Component.extend child (inherits the parent template)',
        ];
    }

    if (registration?.kind === 'override') {
        return ["Component.override registration (patches another component's template)"];
    }

    if (registrations.length > 1) {
        return [
            'multiple registrations resolve to this directory — registration kind and replacement authority are ambiguous',
        ];
    }

    if (templateDiagnostics.length > 0) {
        return templateDiagnostics.map((diagnostic) => diagnostic.message);
    }

    if (!component.template) {
        return ['no template import (render function or inherited template)'];
    }

    if (!KEBAB_NAME.test(name)) {
        return ['component name is not multi-segment kebab-case'];
    }

    if (index.duplicateNames.has(name)) {
        return ['component name registered more than once'];
    }

    // A name the directory does not carry needs a second source agreeing: the template filename.
    if (name !== dirName && path.basename(component.template.twigPath, '.html.twig') !== name) {
        return ['template filename does not match the registered component name'];
    }

    return null;
}

type MigrationOptions = { write?: boolean; replaceOriginals?: boolean; scanRoot?: string; adminSrc?: string };

/** Converts (and with `write` writes) one candidate component; returns the outcome to report. */
async function migrateComponent(
    component: ComponentSource,
    target: { indexFile: string; dir: string; name: string; registration: RegistrationReference | undefined },
    options: { write: boolean; replaceOriginals: boolean; adminSrc: string },
): Promise<{ outcome: Outcome; reasons: string[] }> {
    const { indexFile, dir, name, registration } = target;
    // skipReasons() refuses a component without a template import.
    const template = component.template as TemplateBinding;
    const vuePath = path.join(dir, `${name}.vue`);

    if (fs.existsSync(vuePath)) {
        return { outcome: 'already-migrated', reasons: [describeExistingSfc(vuePath, name)] };
    }

    let converted: ConvertResult;

    try {
        converted = await convertComponent({
            jsSource: component.source,
            twigSource: fs.readFileSync(template.twigPath, 'utf8'),
            componentName: name,
            vuePath,
            lang: indexFile.endsWith('.ts') ? 'ts' : 'js',
            templateImportRange: template.importRange,
            // Per component: a target above `src/` holds Administration and extension components alike.
            extensionTarget: !isContained(options.adminSrc, dir),
        });
    } catch (error) {
        return { outcome: 'error', reasons: [errorText(error)] };
    }

    // Only a single plain registration may replace an entry point; an unregistered directory gets a draft only.
    const outcome = converted.outcome === 'full' && registration === undefined ? 'partial' : converted.outcome;

    if (outcome !== converted.outcome) {
        converted.reasons.push('no registration resolves to this directory — draft only, index.js and twig kept');
    }

    if (!options.write || converted.sfc === null) {
        return { outcome, reasons: converted.reasons };
    }

    const written = writeComponent({
        sfc: converted.sfc,
        full: outcome === 'full',
        replaceOriginals: options.replaceOriginals && registration?.kind === 'register',
        vuePath,
        indexFile,
        jsSource: component.source,
        name,
    });

    return { outcome: written.ok ? outcome : 'error', reasons: [...converted.reasons, ...written.reasons] };
}

async function runMigration(targetDir: string, options: MigrationOptions = {}): Promise<MigrationResult> {
    const write = options.write ?? false;
    const replaceOriginals = options.replaceOriginals ?? false;
    const adminSrc = options.adminSrc ?? ADMIN_SRC;
    const scanRoot = options.scanRoot ?? (isContained(adminSrc, targetDir) ? adminSrc : targetDir);
    const index = collectComponentSourceIndex(scanRoot);
    const isEntryPoint = (file: string): boolean => ['index.js', 'index.ts'].includes(path.basename(file));
    const indexFiles = [...index.files.keys()].filter((file) => isContained(targetDir, file) && isEntryPoint(file)).sort();
    const targetFiles = new Set(indexFiles);
    // Scan errors outside the target have no report row of their own, but still count.
    const outsideScanErrors = index.diagnostics.filter(
        (diagnostic) => !targetFiles.has(diagnostic.file) && diagnostic.isScanError,
    );

    const result: MigrationResult = {
        reports: [],
        stats: { full: 0, partial: 0, skipped: 0, 'already-migrated': 0, error: outsideScanErrors.length },
        inlineOverrides: index.inlineOverrides,
        diagnostics: index.diagnostics,
    };
    // One report row is one stat, counted here so an outcome a failing write changes cannot drift.
    const report = (name: string, dir: string, outcome: Outcome, reasons: string[] = []): void => {
        const registrations = index.registrationsByDir.get(dir) ?? [];
        const registration: ComponentReport['registration'] =
            registrations.length > 1 ? 'ambiguous' : (registrations[0]?.kind ?? 'unregistered');

        result.reports.push({ name, dir, outcome, registration, reasons });
        result.stats[outcome] += 1;
    };

    for (const indexFile of indexFiles) {
        const dir = path.dirname(indexFile);
        const registrations = index.registrationsByDir.get(dir) ?? [];
        const registration = registrations.length === 1 ? registrations[0] : undefined;
        const name = registration?.name ?? path.basename(dir);
        const scanDiagnostics = index.files.get(indexFile);
        const component = index.components.get(indexFile);

        // One unreadable component (permissions, dangling symlinks) must not cost the rest their report.
        try {
            if (!scanDiagnostics || scanDiagnostics.length > 0) {
                const messages = scanDiagnostics?.map((diagnostic) => diagnostic.message) ?? ['source file not found'];

                report(name, dir, 'error', messages);
                continue;
            }

            // Files without a default export are registries or barrels, not components.
            if (!component) {
                continue;
            }

            const skipped = skipReasons(index, component, registrations, name, path.basename(dir));

            if (skipped !== null) {
                report(name, dir, 'skipped', skipped);
                continue;
            }

            const migrated = await migrateComponent(
                component,
                { indexFile, dir, name, registration },
                { write, replaceOriginals, adminSrc },
            );

            report(name, dir, migrated.outcome, migrated.reasons);
        } catch (error) {
            report(name, dir, 'error', [`unexpected failure: ${errorText(error)}`]);
        }
    }

    return result;
}

/** How often each reason refused or downgraded a component, most frequent first. */
function printReasonHistogram(reports: ComponentReport[]): void {
    const histogram = new Map<string, number>();

    for (const entry of reports.filter(({ outcome }) => outcome === 'partial' || outcome === 'skipped')) {
        entry.reasons.forEach((reason) => histogram.set(reason, (histogram.get(reason) ?? 0) + 1));
    }

    if (histogram.size === 0) {
        return;
    }

    console.log('\nReasons (by frequency):');

    for (const [reason, count] of [...histogram.entries()].sort((a, b) => b[1] - a[1])) {
        console.log(`  ${String(count).padStart(4)}  ${reason}`);
    }
}

function modeText(write: boolean, replaceOriginals: boolean): string {
    if (!write) {
        return ' (dry run — nothing written)';
    }

    return replaceOriginals
        ? ' (drafts written; eligible entry points replaced; Twig retained)'
        : ' (validated Vue drafts written; legacy sources retained)';
}

function printReport(result: MigrationResult, targetDir: string, write: boolean, replaceOriginals: boolean): void {
    const classes = new Map<ComponentReport['registration'], number>();

    for (const entry of result.reports) {
        const reasons = entry.reasons.length > 0 ? `  ${entry.reasons.join(', ')}` : '';

        console.log(
            `${entry.outcome.padEnd(17)} ${entry.registration.padEnd(13)} ${entry.name.padEnd(45)} ` +
                `${path.relative(targetDir, entry.dir) || '.'}${reasons}`,
        );
        classes.set(entry.registration, (classes.get(entry.registration) ?? 0) + 1);
    }

    printReasonHistogram(result.reports);

    const { stats } = result;
    const total = stats.full + stats.partial + stats.skipped + stats['already-migrated'] + stats.error;
    const split = COMPONENT_CLASSES.filter((componentClass) => classes.has(componentClass))
        .map((componentClass) => `${classes.get(componentClass)} ${componentClass}`)
        .join(' / ');

    console.log(
        `\n${total} components${split ? ` (${split})` : ''}: ${stats.full} full, ${stats.partial} partial, ` +
            `${stats.skipped} skipped, ${stats['already-migrated']} already migrated, ${stats.error} errors` +
            modeText(write, replaceOriginals),
    );

    if ((result.diagnostics ?? []).length > 0) {
        console.log('\nScan diagnostics:');
        result.diagnostics?.forEach((diagnostic) =>
            console.log(`  ${diagnostic.label}: ${diagnostic.file}: ${diagnostic.message}`),
        );
    }

    if (result.inlineOverrides.length > 0) {
        console.log(
            `${result.inlineOverrides.length} inline Component.override(...) configs found (reported only, not migratable)`,
        );
    }
}

function main(): void {
    const args = process.argv.slice(2);
    const occurrences = (flag: string): number => args.filter((arg) => arg === flag).length;
    const write = occurrences('--write') === 1;
    const replaceOriginals = occurrences('--replace-originals') === 1;
    const positional = args.filter((arg) => !arg.startsWith('--'));
    const flagsAreValid = args.every((arg) => !arg.startsWith('--') || KNOWN_FLAGS.includes(arg));
    const flagsAreUnique = KNOWN_FLAGS.every((flag) => occurrences(flag) <= 1);

    if (positional.length !== 1 || !flagsAreValid || !flagsAreUnique || (replaceOriginals && !write)) {
        console.error(
            'Usage: npm run codemod:sfc-migration -- <path> [--write] [--replace-originals] (replacement requires both flags)',
        );
        process.exitCode = 1;
        return;
    }

    const targetDir = path.resolve(positional[0]);

    if (!fs.existsSync(targetDir) || !fs.statSync(targetDir).isDirectory()) {
        console.error(`Not a directory: ${targetDir}`);
        process.exitCode = 1;
        return;
    }

    if (write) {
        const dirtyPaths = findDirtyPaths(targetDir);

        if (dirtyPaths.length > 0) {
            console.error(
                `Refusing to write into a dirty working tree. Commit or stash these first:\n${dirtyPaths
                    .map((line) => `  ${line}`)
                    .join('\n')}`,
            );
            process.exitCode = 1;
            return;
        }
    }

    runMigration(targetDir, { write, replaceOriginals })
        .then((result) => {
            printReport(result, targetDir, write, replaceOriginals);
            process.exitCode = result.stats.error > 0 ? 1 : 0;
        })
        .catch((error) => {
            console.error(error);
            process.exitCode = 1;
        });
}

if (require.main === module) {
    main();
}

export { runMigration, type MigrationResult };
