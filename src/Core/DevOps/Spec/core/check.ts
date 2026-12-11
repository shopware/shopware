import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import {
    formatReference,
    isBinding,
    rulesWithoutExample,
    uncoveredExamples,
    type Domain,
    type Report,
    type Spec,
    type Warning,
} from './model.ts';
import { currentStateInGoal, isKebabCase, parseDomain, parseSpec } from './parse.ts';
import { compare, scanReferences, SKIPPED_DIRECTORIES, toPosix } from './scan.ts';

export interface CheckOptions {
    /** Paths in the report are relative to it */
    projectDir: string;
    specDir: string;
    /** Absolute directories that contain tests */
    testRoots: string[];
    /** Absolute paths that are never scanned for references */
    excludedPaths?: string[];
}

/**
 * Checks that the behaviour specs and the tests that verify them agree.
 *
 * - A spec sits at `specs/<domain>/<area>/<feature>.md`. Its domain is registered by `specs/<domain>/README.md`,
 *   whose front matter lists the domain's areas.
 * - An example of an `implemented` spec without a test is an error, of an `agreed` spec a warning.
 *   `exploring` and `retired` specs are not checked for coverage.
 * - A business rule of an `agreed` or `implemented` spec that no example names is a warning.
 * - A goal that argues from the current state of the application, for example with "today", is a warning.
 *   `retired` specs are not checked.
 * - A test that references an example no spec declares, or an example of a `retired` spec, is an error.
 *   This catches an example that was renamed or removed while a test still claims to verify it.
 */
export function check(options: CheckOptions): Report {
    const errors: string[] = [];
    const warnings: Warning[] = [];
    const { specs, domains } = loadSpecs(options, errors);
    const references = scanReferences(options.projectDir, options.testRoots, options.excludedPaths ?? []);

    const declared = new Map<string, Spec>();
    for (const spec of specs) {
        for (const example of spec.examples) {
            declared.set(example.id, spec);
        }

        if (spec.examples.length === 0 && isBinding(spec.status)) {
            errors.push(`${spec.path}: an ${spec.status} spec needs at least one example`);
        }
    }

    for (const [exampleId, locations] of Object.entries(references)) {
        const spec = declared.get(exampleId);
        const where = locations.map(formatReference).join(', ');

        if (spec === undefined) {
            errors.push(`${where} references ${exampleId}, which no spec declares`);
        } else if (spec.status === 'retired') {
            errors.push(`${where} references ${exampleId} of the retired spec ${spec.id}`);
        }
    }

    const report: Report = { domains, specs, references, errors, warnings };

    for (const spec of specs) {
        const currentState = spec.status === 'retired' ? [] : currentStateInGoal(spec.body);
        if (currentState.length > 0) {
            warnings.push({
                kind: 'goal-names-current-state',
                message:
                    `${spec.path}: the goal says ${currentState.map((phrase) => `"${phrase}"`).join(', ')}; ` +
                    'state what the user needs instead of how the application works now',
            });
        }

        if (isBinding(spec.status)) {
            for (const ruleId of rulesWithoutExample(spec)) {
                warnings.push({ kind: 'rule-without-example', message: `${spec.path}: rule ${ruleId} has no example` });
            }
        }

        for (const exampleId of uncoveredExamples(report, spec)) {
            if (spec.status === 'implemented') {
                errors.push(`${spec.path}: example ${exampleId} of an implemented spec has no test`);
            } else if (spec.status === 'agreed') {
                warnings.push({
                    kind: 'example-without-test',
                    message: `${spec.path}: example ${exampleId} has no test yet`,
                });
            }
        }
    }

    return report;
}

function loadSpecs(options: CheckOptions, errors: string[]): { specs: Spec[]; domains: Domain[] } {
    const { projectDir, specDir } = options;
    const relativeSpecDir = toPosix(relative(projectDir, specDir));
    const domains = new Map<string, Domain | null>();
    const specs: Spec[] = [];
    const specIds = new Map<string, string>();

    if (!existsSync(specDir)) {
        return { specs, domains: [] };
    }

    const domainOf = (name: string): Domain | null => {
        if (!domains.has(name)) {
            domains.set(name, loadDomain(projectDir, join(specDir, name), name, errors));
        }

        return domains.get(name) ?? null;
    };

    for (const file of specFiles(specDir).sort(compare)) {
        const path = toPosix(relative(projectDir, file));
        const segments = relative(specDir, file).split(sep);

        if (segments.length !== 3) {
            errors.push(`${path}: a spec must be at ${relativeSpecDir}/<domain>/<area>/<feature>.md`);

            continue;
        }

        const [domainName, area, fileName] = segments;

        if (!isKebabCase(fileName.slice(0, -'.md'.length))) {
            errors.push(`${path}: the file name must be kebab-case`);

            continue;
        }

        const domain = domainOf(domainName);
        if (domain === null) {
            continue;
        }

        if (!(area in domain.areas)) {
            errors.push(`${path}: area "${area}" is not listed in ${relativeSpecDir}/${domainName}/README.md`);

            continue;
        }

        const spec = parseSpec(path, domainName, area, readFileSync(file, 'utf8'), errors);
        if (spec === null) {
            continue;
        }

        const existing = specIds.get(spec.id);
        if (existing !== undefined) {
            errors.push(`${path}: spec ID ${spec.id} is already used by ${existing}`);

            continue;
        }

        specIds.set(spec.id, path);
        specs.push(spec);
    }

    // A registered domain without specs yet still belongs to the model.
    for (const entry of readdirSync(specDir, { withFileTypes: true })) {
        if (entry.isDirectory() && existsSync(join(specDir, entry.name, 'README.md'))) {
            domainOf(entry.name);
        }
    }

    const registered = [...domains.values()].filter((domain): domain is Domain => domain !== null);

    return { specs, domains: registered.sort((a, b) => compare(a.name, b.name)) };
}

/**
 * Reports a missing or invalid registration once per domain, not once per spec in it.
 */
function loadDomain(projectDir: string, domainDir: string, name: string, errors: string[]): Domain | null {
    const readme = join(domainDir, 'README.md');
    const relativeDomainDir = toPosix(relative(projectDir, domainDir));

    if (!isKebabCase(name)) {
        errors.push(`${relativeDomainDir}: domain "${name}" must be kebab-case`);

        return null;
    }

    if (!existsSync(readme) || !statSync(readme).isFile()) {
        errors.push(
            `${relativeDomainDir}: domain "${name}" is not registered, add ${toPosix(relative(projectDir, readme))}`,
        );

        return null;
    }

    return parseDomain(toPosix(relative(projectDir, readme)), name, readFileSync(readme, 'utf8'), errors);
}

/** Every Markdown file except README.md files and `_`-prefixed files such as the template */
function specFiles(directory: string): string[] {
    const files: string[] = [];

    for (const entry of readdirSync(directory, { withFileTypes: true })) {
        const path = join(directory, entry.name);

        if (entry.isDirectory()) {
            if (!SKIPPED_DIRECTORIES.has(entry.name)) {
                files.push(...specFiles(path));
            }
        } else if (
            entry.isFile() &&
            entry.name.endsWith('.md') &&
            entry.name !== 'README.md' &&
            !entry.name.startsWith('_')
        ) {
            files.push(path);
        }
    }

    return files;
}
