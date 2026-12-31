/**
 * Maps the CI pipeline of a checkout into an inventory: every workflow with its triggers and jobs,
 * every composite action, and how they call each other.
 *
 * The `sw-ci-mapper` skill runs it on each target (trunk, a maintenance branch, another repository)
 * and adds what the files cannot tell: the purpose of each job.
 *
 * The pages a person reads are rendered by `ci-inventory-pages.ts` from this inventory and a notes file.
 *
 * Usage: node ci-inventory.ts <checkout> json
 *        node ci-inventory.ts <checkout> compare <earlier inventory.json>
 *        node ci-inventory.ts <checkout> pages <notes.json> <output directory>
 *        node ci-inventory.ts <checkout> confluence <media.json> <output directory>
 *
 * @internal Tooling for the owners of the CI pipeline, not an API for extensions.
 */

import { existsSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { parse } from 'yaml';
import {
    DIAGRAM_CONFIG,
    extractDiagrams,
    findNoteGaps,
    renderActionsPage,
    renderAuditPage,
    renderConfluencePage,
    renderJobsPage,
    renderOverviewPage,
    renderWorkflowsPage,
    splitConfluencePage,
    styleDiagram,
    type ConfluencePart,
    type Notes,
} from './ci-inventory-pages.ts';

export type JobEntry = {
    id: string;
    name: string;
    runsOn: string;
    needs: string[];
    /** The `if` of the job, null when it always runs once its needs are met. */
    condition: string | null;
    /** The reusable workflow the job calls, when it runs no steps of its own. */
    calls: string | null;
    actions: string[];
    scripts: string[];
    /** The npm packages installed in `.github/bin/js` the job imports its logic from. */
    packages: string[];
    /** The workflows of other repositories the job starts and waits for, the downstream pipelines. */
    dispatches: Dispatch[];
};

export type Dispatch = { repository: string; workflow: string };

export type WorkflowEntry = {
    file: string;
    name: string;
    /** Compiled from a `.md` agentic workflow source, never edited by hand. */
    compiled: boolean;
    triggers: string[];
    schedules: string[];
    /** The branch filters of the push trigger, empty when it has none or the workflow has no push trigger. */
    pushBranches: string[];
    /** The path filters of the triggers: the event only starts the workflow for a change inside `paths` and outside `ignored`. */
    pathFilters: PathFilter[];
    jobs: JobEntry[];
};

export type PathFilter = { event: string; paths: string[]; ignored: string[] };

export type ActionEntry = {
    path: string;
    name: string;
    description: string;
    actions: string[];
    scripts: string[];
    packages: string[];
};

export type Inventory = {
    workflows: WorkflowEntry[];
    actions: ActionEntry[];
    /** The version a pinned commit stands for, keyed `action@commit`, from the comment after the pin. */
    versions?: Record<string, string>;
};

export type InventoryChanges = { added: string[]; removed: string[]; changed: string[] };

type Mapping = Record<string, unknown>;

const SCRIPT_REFERENCE = /\.github\/bin\/[\w./-]+\.(?:ts|mjs|js|sh|bash|php|py)/g;
/** An import from a package installed in `.github/bin/js`: the job has no script of the repository to read. */
const PACKAGE_REFERENCE = /\.github\/bin\/js\/node_modules\/((?:@[\w.-]+\/)?[\w.-]+)/g;

const isMapping = (value: unknown): value is Mapping => typeof value === 'object' && value !== null && !Array.isArray(value);

const toList = (value: unknown): string[] => {
    if (typeof value === 'string') {
        return [value];
    }

    return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
};

const unique = (values: string[]): string[] => [...new Set(values)].sort();

const describeRunner = (runsOn: unknown): string => {
    if (isMapping(runsOn)) {
        return toList(runsOn.labels).join(', ') || String(runsOn.group ?? '');
    }

    return toList(runsOn).join(', ');
};

/** The actions, repository scripts and installed packages a list of steps uses, whether in `run` or in an inline `github-script`. */
const readSteps = (steps: unknown): { actions: string[]; scripts: string[]; packages: string[] } => {
    const actions: string[] = [];
    const scripts: string[] = [];
    const packages: string[] = [];

    for (const step of Array.isArray(steps) ? steps.filter(isMapping) : []) {
        if (typeof step.uses === 'string') {
            actions.push(step.uses);
        }

        const inline = isMapping(step.with) ? step.with.script : undefined;
        for (const text of [step.run, inline]) {
            if (typeof text === 'string') {
                scripts.push(...(text.match(SCRIPT_REFERENCE) ?? []).filter((path) => !path.includes('/node_modules/')));
                packages.push(...[...text.matchAll(PACKAGE_REFERENCE)].map((match) => match[1]));
            }
        }
    }

    return { actions: unique(actions), scripts: unique(scripts), packages: unique(packages) };
};

/** The action that starts a workflow in another repository and waits for its result. */
const DISPATCH_ACTION = 'shopware/github-actions/downstream@';

const readDispatches = (steps: unknown): Dispatch[] =>
    (Array.isArray(steps) ? steps.filter(isMapping) : [])
        .filter((step) => typeof step.uses === 'string' && step.uses.startsWith(DISPATCH_ACTION) && isMapping(step.with))
        .map((step) => step.with as Mapping)
        .map((inputs) => ({ repository: String(inputs.repo ?? ''), workflow: String(inputs.workflow ?? '') }));

type Triggers = { triggers: string[]; schedules: string[]; pushBranches: string[]; pathFilters: PathFilter[] };

const readTriggers = (on: unknown): Triggers => {
    if (!isMapping(on)) {
        return { triggers: toList(on).sort(), schedules: [], pushBranches: [], pathFilters: [] };
    }

    const schedule = Array.isArray(on.schedule) ? on.schedule.filter(isMapping) : [];

    return {
        triggers: Object.keys(on).sort(),
        schedules: schedule.map((entry) => String(entry.cron ?? '')).filter((cron) => cron !== ''),
        pushBranches: isMapping(on.push) ? toList(on.push.branches) : [],
        pathFilters: Object.entries(on)
            .filter((entry): entry is [string, Mapping] => isMapping(entry[1]))
            .map(([event, filter]) => ({ event, paths: toList(filter.paths), ignored: toList(filter['paths-ignore']) }))
            .filter((filter) => filter.paths.length > 0 || filter.ignored.length > 0)
            .sort((left, right) => left.event.localeCompare(right.event)),
    };
};

/** A name or description of the checkout on one line, so that it cannot start a heading or a code block on a page. */
const oneLine = (value: unknown, fallback: string): string =>
    typeof value === 'string' ? value.replace(/\s+/g, ' ').trim() : fallback;

/** Parses a YAML file of the checkout, naming the file when it cannot be read. */
function parseFile(file: string, source: string): unknown {
    try {
        return parse(source);
    } catch (error) {
        throw new Error(`Cannot parse ${file}: ${error instanceof Error ? error.message : String(error)}`, {
            cause: error,
        });
    }
}

/** The expression of a job condition, without the markers when the whole condition is one `${{ }}` block. */
function readCondition(condition: unknown): string | null {
    if (condition === undefined) {
        return null;
    }

    const text = String(condition).trim();
    const block = /^\$\{\{([\s\S]*)\}\}$/.exec(text);

    return block === null || block[1].includes('${{') ? text : block[1].trim();
}

export function parseWorkflow(file: string, source: string): WorkflowEntry {
    const document = parseFile(file, source);
    const workflow = isMapping(document) ? document : {};
    const jobs = isMapping(workflow.jobs) ? workflow.jobs : {};

    return {
        file,
        name: oneLine(workflow.name, file),
        compiled: file.endsWith('.lock.yml'),
        ...readTriggers(workflow.on),
        jobs: Object.entries(jobs)
            .filter((entry): entry is [string, Mapping] => isMapping(entry[1]))
            .map(([id, job]) => ({
                id,
                name: oneLine(job.name, id),
                runsOn: describeRunner(job['runs-on']),
                needs: toList(job.needs),
                condition: readCondition(job.if),
                calls: typeof job.uses === 'string' ? job.uses : null,
                ...readSteps(job.steps),
                dispatches: readDispatches(job.steps),
            })),
    };
}

export function parseCompositeAction(path: string, source: string): ActionEntry {
    const document = parseFile(path, source);
    const action = isMapping(document) ? document : {};
    const runs = isMapping(action.runs) ? action.runs : {};

    return {
        path,
        name: oneLine(action.name, path),
        description: oneLine(action.description, ''),
        ...readSteps(runs.steps),
    };
}

const VERSION_COMMENT = /uses:\s*["']?([\w./-]+@[0-9a-f]{40})["']?[ \t]+#[ \t]*(\S+)/g;

/** The version named in the comment after each pinned action, keyed `action@commit`. */
export function readVersionLabels(source: string): Record<string, string> {
    return Object.fromEntries([...source.matchAll(VERSION_COMMENT)].map((match) => [match[1], match[2]]));
}

export function collectInventory(checkout: string): Inventory {
    const workflowDirectory = join(checkout, '.github/workflows');
    const actionDirectory = join(checkout, '.github/actions');

    // A wrong path must not pass for a repository without a pipeline: a comparison would report every workflow as removed.
    if (!existsSync(workflowDirectory)) {
        throw new Error(`No .github/workflows directory in "${checkout}".`);
    }

    const workflowSources = readdirSync(workflowDirectory)
        .filter((file) => /\.ya?ml$/.test(file))
        .sort()
        .map((file) => ({ file, source: readFileSync(join(workflowDirectory, file), 'utf8') }));
    const actionSources = existsSync(actionDirectory)
        ? readdirSync(actionDirectory)
              .sort()
              .flatMap((directory) =>
                  ['action.yml', 'action.yaml']
                      .map((file) => join(actionDirectory, directory, file))
                      .filter((file) => existsSync(file))
                      .map((file) => ({
                          path: `.github/actions/${directory}`,
                          source: readFileSync(file, 'utf8'),
                      })),
              )
        : [];
    const workflows = workflowSources.map(({ file, source }) => parseWorkflow(file, source));
    const actions = actionSources.map(({ path, source }) => parseCompositeAction(path, source));
    const versions = Object.assign(
        {},
        ...[...workflowSources, ...actionSources].map(({ source }) => readVersionLabels(source)),
    ) as Record<string, string>;

    return { workflows, actions, versions };
}

/** What differs between two inventories, as `file` for workflows and actions and `file#job` for jobs. */
export function compareInventories(before: Inventory, after: Inventory): InventoryChanges {
    // A snapshot taken before the packages were recorded has none: that alone is no change.
    const comparable = <T extends { packages?: string[] }>({ packages = [], ...entry }: T): string =>
        JSON.stringify({ ...entry, packages });
    const flatten = (inventory: Inventory): Map<string, string> => {
        const entries = new Map<string, string>();

        for (const { jobs, ...workflow } of inventory.workflows) {
            entries.set(workflow.file, JSON.stringify(workflow));
            for (const job of jobs) {
                entries.set(`${workflow.file}#${job.id}`, comparable(job));
            }
        }
        for (const action of inventory.actions) {
            entries.set(action.path, comparable(action));
        }

        return entries;
    };

    const old = flatten(before);
    const current = flatten(after);

    return {
        added: [...current.keys()].filter((key) => !old.has(key)).sort(),
        removed: [...old.keys()].filter((key) => !current.has(key)).sort(),
        changed: [...current.keys()].filter((key) => old.has(key) && old.get(key) !== current.get(key)).sort(),
    };
}

/** The files of the `pages` mode, keyed by their path in the output directory. */
export function renderOutputFiles(inventory: Inventory, notes: Notes): Record<string, string> {
    const pages = {
        [notes.target]: renderOverviewPage(inventory, notes),
        [`${notes.target}-audit`]: renderAuditPage(notes),
        [`${notes.target}-workflows`]: renderWorkflowsPage(inventory, notes),
        [`${notes.target}-jobs`]: renderJobsPage(inventory, notes),
        [`${notes.target}-actions`]: renderActionsPage(inventory, notes),
    };
    const files: Record<string, string> = {
        'diagrams/mermaid.json': JSON.stringify(DIAGRAM_CONFIG, null, 2),
    };

    for (const [name, page] of Object.entries(pages)) {
        files[`${name}.md`] = page;
        // One file per diagram, numbered in page order, ready to be drawn as an image.
        extractDiagrams(page).forEach((diagram, index) => {
            files[`diagrams/${name}-${index + 1}.mmd`] = `${styleDiagram(diagram)}\n`;
        });
    }
    files[`${notes.target}.json`] = JSON.stringify(inventory, null, 2);

    return files;
}

/** The Confluence body of a page in parts, each with the block it follows; `readImage` returns a drawn diagram. */
export function renderConfluenceParts(
    name: string,
    page: string,
    contentId: string,
    files: Record<string, string>,
    readImage: (image: string) => Buffer,
): ConfluencePart[] {
    const images = extractDiagrams(page).map((_, index) => {
        const image = `${name}-${index + 1}.png`;
        if (files[image] === undefined) {
            throw new Error(`No uploaded file for ${image}.`);
        }

        // A PNG states its width in bytes 16 to 19; the images are drawn at twice their size.
        return { id: files[image], width: readImage(image).readUInt32BE(16) / 2 };
    });

    // A request carries about 30 000 characters of body comfortably.
    return splitConfluencePage(renderConfluencePage(page, images, `contentId-${contentId}`), 28000);
}

if (import.meta.url === `file://${process.argv[1]}`) {
    const [
        checkout = '.',
        mode = 'json',
        file = '',
        outputDirectory = '',
    ] = process.argv.slice(2);
    // The arguments each mode needs after the checkout and the mode.
    const usage: Record<string, string[]> = {
        json: [],
        compare: ['<earlier inventory.json>'],
        pages: ['<notes.json>', '<output directory>'],
        confluence: ['<media.json>', '<output directory>'],
    };
    const collect = (): Inventory => collectInventory(checkout);
    const read = <T>(): T => JSON.parse(readFileSync(file, 'utf8')) as T;
    const modes: Record<string, () => void> = {
        json: () => console.log(JSON.stringify(collect(), null, 2)),
        compare: () => console.log(JSON.stringify(compareInventories(read<Inventory>(), collect()), null, 2)),
        pages: () => {
            const notes = read<Notes>();
            const inventory = collect();

            mkdirSync(join(outputDirectory, 'diagrams'), { recursive: true });
            for (const [path, content] of Object.entries(renderOutputFiles(inventory, notes))) {
                writeFileSync(join(outputDirectory, path), content);
            }
            // What the notes miss goes to the error output, so a run cannot pass for complete unnoticed.
            console.error(JSON.stringify(findNoteGaps(inventory, notes), null, 2));
        },
        confluence: () => {
            // Per page: the Confluence page it is published to and the uploaded file of each diagram image.
            const media = read<Record<string, { contentId: string; files: Record<string, string> }>>();
            const directory = join(outputDirectory, 'confluence');

            mkdirSync(directory, { recursive: true });
            for (const [name, { contentId, files }] of Object.entries(media)) {
                const page = readFileSync(join(outputDirectory, `${name}.md`), 'utf8');
                const parts = renderConfluenceParts(name, page, contentId, files, (image) =>
                    readFileSync(join(outputDirectory, 'diagrams', image)),
                );

                parts.forEach((part, index) => {
                    writeFileSync(join(directory, `${name}.part${index + 1}.html`), part.html);
                    console.log(
                        `${name}.part${index + 1}.html: ${part.html.length} characters, ${
                            part.after === null ? 'the body to start with' : `insert after ${part.after}`
                        }`,
                    );
                });
                console.log(`${name}: ${extractDiagrams(page).length} images, ${parts.length} parts`);
            }
        },
    };

    if (!(mode in modes)) {
        console.error(`Unknown mode "${mode}", expected one of: ${Object.keys(modes).join(', ')}`);
        process.exit(1);
    }
    if ([file, outputDirectory].slice(0, usage[mode].length).includes('')) {
        console.error(`Usage: node ci-inventory.ts <checkout> ${[mode, ...usage[mode]].join(' ')}`);
        process.exit(1);
    }

    modes[mode]();
}
