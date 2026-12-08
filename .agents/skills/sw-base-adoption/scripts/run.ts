/**
 * Collects the input of a base-adoption audit for the repository in the current directory: the
 * range of base commits to audit, the files the branch owns, one item per class and path the range
 * changed, and the pull request provenance of the head. Prints the path of the written
 * base-adoption-input.json.
 *
 *   node run.ts --base <ref> [--head <ref>] [--merge <ref>] [--since <ref>] [--out <dir>]
 *
 * Exit codes: 0 success (noop included), 2 usage error or invalid ref, 1 any other failure.
 * SW_BASE_ADOPTION_GH names the gh executable; tests point it at a stub.
 */

import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { closeSync, mkdirSync, mkdtempSync, openSync, realpathSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const USAGE = 'node run.ts --base <ref> [--head <ref>] [--merge <ref>] [--since <ref>] [--out <dir>]';
const OUTPUT_FILE = 'base-adoption-input.json';
// A ref argument is a branch-style name: never an option, and never a revision expression such as
// `HEAD~1` or `@{-1}`, so it cannot reach git's option parser or its reflog.
const REF_PATTERN = /^[A-Za-z0-9._/-]+$/;
// `--end-of-options` arrived in git 2.24.
const MIN_GIT = { major: 2, minor: 24 };

type ItemClass =
    | 'gate'
    | 'bc-convention'
    | 'guideline'
    | 'release-note'
    | 'migration-tooling'
    | 'dependency'
    | 'reusable-surface';

// Maps a gate-class path to the gate that enforces it; the first matching row wins. A gate-class
// path that no row matches gets the gate id `unmapped`.
export const GATE_RULES = [
    { pattern: /^(.*\/)?phpstan[^/]*\.neon[^/]*$/, gate: 'phpstan' },
    // Included by phpstan.neon.dist.
    { pattern: /^phpstan-(baseline|paths)\.php$/, gate: 'phpstan' },
    { pattern: /^src\/Core\/DevOps\/StaticAnalyze\/PHPStan\//, gate: 'phpstan' },
    { pattern: /^(.*\/)?\.php-cs-fixer[^/]*\.php$/, gate: 'cs' },
    { pattern: /^(.*\/)?rector\.php$/, gate: 'rector' },
    { pattern: /^(.*\/)?phpunit[^/]*\.xml\.dist$/, gate: 'phpunit' },
    { pattern: /^src\/Administration\/Resources\/app\/administration\/(eslint\.config\.[^/]+$|eslint-rules\/)/, gate: 'eslint-admin' },
    { pattern: /^src\/Storefront\/Resources\/app\/storefront\/eslint\.config\.[^/]+$/, gate: 'eslint-storefront' },
    { pattern: /^src\/Storefront\/Resources\/app\/administration\/eslint\.config\.[^/]+$/, gate: 'eslint-storefront-admin-modules' },
    { pattern: /^(.*\/)?(\.stylelintrc[^/]*|stylelint\.config\.[^/]+)$/, gate: 'stylelint' },
    { pattern: /^(.*\/)?\.fallowrc\.json$/, gate: 'fallow' },
    { pattern: /^src\/Administration\/Resources\/app\/administration\/scripts\/generate-public-api\//, gate: 'admin-public-api' },
    { pattern: /^src\/Administration\/Resources\/app\/administration\/scripts\/generate-shopware-modules\//, gate: 'admin-shopware-modules' },
] as const;

type GateId = (typeof GATE_RULES)[number]['gate'] | 'unmapped';

export const GATE_IDS: readonly GateId[] = [...new Set<GateId>(GATE_RULES.map((rule) => rule.gate)), 'unmapped'];

type PatternRule = { class: ItemClass | 'none'; pattern: RegExp; addedOnly?: true };
type GateTableRule = { class: 'gate'; gateTable: true };

// The class of a changed path is the class of the first row that matches it; `none` and no match
// give no item. `addedOnly` rows match only an added path. The gate-table row matches every path
// of GATE_RULES.
export const CLASS_RULES: ReadonlyArray<PatternRule | GateTableRule> = [
    { class: 'none', pattern: /(^|\/)(__fixtures__|_fixtures|__snapshots__|fixtures)\// },
    { class: 'none', pattern: /^\.agents\/skills\/[^/]+\/(tests|scripts)\// },
    { class: 'gate', gateTable: true },
    { class: 'gate', pattern: /^\.github\/workflows\/[^/]*\.ya?ml$/ },
    { class: 'gate', pattern: /^src\/Core\/DevOps\/StaticAnalyze\// },
    { class: 'gate', pattern: /^src\/(Administration|Storefront)\/Resources\/app\/[^/]+\/eslint\.config\.[^/]+$/ },
    { class: 'gate', pattern: /^(.*\/)?eslint-rules\// },
    { class: 'gate', pattern: /^(.*\/)?\.prettierrc[^/]*$/ },
    { class: 'gate', pattern: /^(.*\/)?tsconfig[^/]*\.json$/ },
    { class: 'bc-convention', pattern: /^src\/Core\/Framework\/Deprecation\// },
    { class: 'bc-convention', pattern: /^\.bc-exclude\.php$/ },
    { class: 'release-note', pattern: /^(RELEASE_INFO|UPGRADE)-[^/]*\.md$/ },
    { class: 'guideline', pattern: /^adr\// },
    { class: 'guideline', pattern: /^coding-guidelines\// },
    { class: 'guideline', pattern: /^(.*\/)?AGENTS\.md$/ },
    { class: 'guideline', pattern: /^\.agents\/skills\// },
    { class: 'guideline', pattern: /^(.*\/)?technical-docs\// },
    { class: 'migration-tooling', pattern: /^(.*\/)?codemods\// },
    { class: 'dependency', pattern: /^(.*\/)?composer\.json$/ },
    { class: 'dependency', pattern: /^(.*\/)?package\.json$/ },
    { class: 'gate', pattern: /^\.github\/actions\// },
    { class: 'gate', pattern: /^\.github\/bin\// },
    { class: 'none', pattern: /\/scripts\// },
    { class: 'reusable-surface', pattern: /^src\/Core\/Test\/Stub\//, addedOnly: true },
    { class: 'reusable-surface', pattern: /^tests\/(.*\/)?Stub[^/]*\//, addedOnly: true },
    { class: 'none', pattern: /^(.*\/)?[^/]*\.spec\.[^/]*$/ },
    { class: 'none', pattern: /^(.*\/)?public-api\// },
    { class: 'none', pattern: /^(.*\/)?Migration\// },
    { class: 'none', pattern: /^(.*\/)?Resources\/public\// },
    { class: 'none', pattern: /\.d\.ts$/ },
    { class: 'reusable-surface', pattern: /^src\/.*\.(php|ts|js|vue)$/, addedOnly: true },
];

type Change = { letter: string; path: string };
type Commit = { sha: string; changes: Change[] };

type Item = {
    id: string;
    class: ItemClass;
    path: string;
    commits: string[];
    detail: string;
    rank?: number;
};

type HeadPr = { number: number; author: string; head_matches: boolean } | null;

type Mode = 'pending' | 'merge' | 'last-merge' | 'noop';

type Scope = {
    mode: Mode;
    head: string;
    base: string;
    merge: string | null;
    rangeFrom: string | null;
    rangeTo: string | null;
    ownedBase: string | null;
};

type Args = { base: string; head?: string; merge?: string; since?: string; out?: string };

type Env = Record<string, string | undefined>;

class UsageError extends Error {}

function gateOf(path: string): GateId {
    return GATE_RULES.find((rule) => rule.pattern.test(path))?.gate ?? 'unmapped';
}

function classifyPath(letter: string, path: string): ItemClass | undefined {
    for (const rule of CLASS_RULES) {
        if ('gateTable' in rule) {
            if (GATE_RULES.some((gate) => gate.pattern.test(path))) {
                return 'gate';
            }
            continue;
        }
        if (rule.addedOnly === true && letter !== 'A') {
            continue;
        }
        if (rule.pattern.test(path)) {
            return rule.class === 'none' ? undefined : rule.class;
        }
    }

    return undefined;
}

// The name a new helper is used by: the file name without extension, or the directory of an index file.
function symbolOf(path: string): string {
    const parts = path.split('/');
    const base = parts[parts.length - 1];
    if ((base === 'index.ts' || base === 'index.js') && parts.length > 1) {
        return parts[parts.length - 2];
    }

    return base.replace(/\.[^.]*$/, '');
}

// One migration tool is one item: its path is the tool's directory below codemods/.
function itemPath(itemClass: ItemClass, path: string): string {
    const tool = itemClass === 'migration-tooling' ? /^(.*\/)?codemods\/[^/]+\//.exec(path) : null;

    return tool === null ? path : tool[0].slice(0, -1);
}

function compareStrings(a: string, b: string): number {
    if (a === b) {
        return 0;
    }

    return a < b ? -1 : 1;
}

/**
 * Builds the items of the range from its commits, newest first: one item per class and path
 * listing every commit that changed it, and one reusable-surface item per added source file or
 * test stub, ranked by the number of files its commit modified.
 */
export function buildItems(commits: Commit[]): Item[] {
    const items = new Map<string, Item>();
    for (const commit of commits) {
        const modified = commit.changes.filter((change) => change.letter === 'M').length;
        for (const change of commit.changes) {
            const itemClass = classifyPath(change.letter, change.path);
            if (itemClass === undefined) {
                continue;
            }
            if (itemClass === 'reusable-surface') {
                const id = `${itemClass}:${commit.sha.slice(0, 12)}:${change.path}`;
                items.set(id, { id, class: itemClass, path: change.path, commits: [commit.sha], detail: symbolOf(change.path), rank: modified });
                continue;
            }
            const path = itemPath(itemClass, change.path);
            const id = `${itemClass}:${path}`;
            const item = items.get(id);
            if (item === undefined) {
                const detail = itemClass === 'gate' ? gateOf(path) : change.letter;
                items.set(id, { id, class: itemClass, path, commits: [commit.sha], detail });
                continue;
            }
            if (!item.commits.includes(commit.sha)) {
                item.commits.push(commit.sha);
            }
        }
    }

    return [...items.values()].sort((a, b) =>
        compareStrings(a.class, b.class)
        || (b.rank ?? 0) - (a.rank ?? 0)
        || compareStrings(a.path, b.path)
        || compareStrings(a.id, b.id));
}

/**
 * The provenance of the head from the open pull requests whose head branch is `branch`: null for
 * none, and an error for more than one, since the head then has no single pull request.
 */
export function headPr(branch: string, listed: unknown, headSha: string): HeadPr {
    if (!Array.isArray(listed)) {
        throw new Error(`gh pr list for ${branch} did not return a list: ${JSON.stringify(listed)}`);
    }
    if (listed.length === 0) {
        return null;
    }
    if (listed.length > 1) {
        const numbers = listed.map((pr: { number?: unknown }) => `#${String(pr?.number)}`).join(', ');
        throw new Error(`${listed.length} open pull requests have the head branch ${branch}: ${numbers}`);
    }
    const pr = listed[0] as { number?: unknown; author?: { login?: unknown }; headRefOid?: unknown };
    if (typeof pr?.number !== 'number' || typeof pr.author?.login !== 'string' || typeof pr.headRefOid !== 'string') {
        throw new Error(`gh pr list for ${branch} returned an unexpected pull request: ${JSON.stringify(pr)}`);
    }

    return { number: pr.number, author: pr.author.login, head_matches: pr.headRefOid === headSha };
}

function parseArgs(argv: string[]): Args | 'help' {
    const values: Partial<Record<'head' | 'base' | 'merge' | 'since' | 'out', string>> = {};
    for (let i = 0; i < argv.length; i += 2) {
        const flag = argv[i];
        if (flag === '-h' || flag === '--help') {
            return 'help';
        }
        if (flag !== '--head' && flag !== '--base' && flag !== '--merge' && flag !== '--since' && flag !== '--out') {
            throw new UsageError(`unknown argument ${flag}`);
        }
        const value = argv[i + 1];
        if (value === undefined || value === '') {
            throw new UsageError(`missing value for ${flag}`);
        }
        values[flag.slice(2) as keyof typeof values] = value;
    }
    if (values.base === undefined) {
        throw new UsageError('missing required argument --base');
    }

    return { ...values, base: values.base };
}

type Run = { status: number; stdout: string; stderr: string };

function spawn(command: string, args: string[], cwd: string): Run {
    const result = spawnSync(command, args, { cwd, encoding: 'utf8', maxBuffer: 1024 ** 3 });
    if (result.error !== undefined) {
        throw new Error(`${command} ${args.join(' ')} could not run: ${result.error.message}`);
    }
    if (result.status === null) {
        throw new Error(`${command} ${args.join(' ')} was killed by ${result.signal}`);
    }

    return { status: result.status, stdout: result.stdout, stderr: result.stderr };
}

function gitIn(root: string) {
    // Runs git and returns its exit code, which must be one of `accepted`.
    const status = (args: string[], accepted: number[]): Run => {
        const run = spawn('git', args, root);
        if (!accepted.includes(run.status)) {
            throw new Error(`git ${args.join(' ')} failed with exit ${run.status}: ${run.stderr.trim()}`);
        }

        return run;
    };

    return {
        status,
        out: (args: string[]): string => status(args, [0]).stdout,
        isAncestor: (a: string, b: string): boolean => status(['merge-base', '--is-ancestor', a, b], [0, 1]).status === 0,
        mergeBase: (a: string, b: string): string => {
            const run = status(['merge-base', a, b], [0, 1]);
            if (run.status === 1) {
                throw new Error(`no merge base between ${a} and ${b}`);
            }

            return run.stdout.trim();
        },
    };
}

type Git = ReturnType<typeof gitIn>;

function checkGitVersion(cwd: string): void {
    const version = gitIn(cwd).out(['version']).trim();
    const match = /^git version (\d+)\.(\d+)/.exec(version);
    if (match === null) {
        throw new Error(`cannot parse the git version from "${version}"`);
    }
    const major = Number(match[1]);
    const minor = Number(match[2]);
    if (major < MIN_GIT.major || (major === MIN_GIT.major && minor < MIN_GIT.minor)) {
        throw new Error(`git ${MIN_GIT.major}.${MIN_GIT.minor} or newer required, found ${version}`);
    }
}

// A ref argument must be a branch-style name that names a commit; anything else is a usage error.
function resolveRef(git: Git, ref: string): string {
    if (ref.startsWith('-') || !REF_PATTERN.test(ref)) {
        throw new UsageError(`invalid ref ${ref}: a ref may contain only letters, digits, ".", "_", "/" and "-", and may not start with "-"`);
    }

    return resolveCommit(git, ref);
}

function resolveCommit(git: Git, ref: string): string {
    const run = git.status(['rev-parse', '--verify', '--quiet', '--end-of-options', `${ref}^{commit}`], [0, 1]);
    if (run.status !== 0) {
        throw new UsageError(`unknown ref ${ref}`);
    }

    return run.stdout.trim();
}

// The newest two-parent commit on the head's first-parent chain whose second parent the base contains.
function findLastMerge(git: Git, head: string, base: string): { merge: string; first: string; second: string } | null {
    const lines = git.out(['rev-list', '--first-parent', '--min-parents=2', '--parents', head, '--']).split('\n');
    for (const line of lines) {
        const [merge, first, second, ...extra] = line.split(' ');
        if (second === undefined || extra.length > 0) {
            continue;
        }
        if (git.isAncestor(second, base)) {
            return { merge, first, second };
        }
    }

    return null;
}

function resolveScope(git: Git, args: Args): Scope {
    const base = resolveRef(git, args.base);
    const since = args.since === undefined ? null : resolveRef(git, args.since);
    let scope: Scope;
    if (args.merge !== undefined) {
        const merge = resolveRef(git, args.merge);
        const head = args.head === undefined ? merge : resolveRef(git, args.head);
        const [, first, second, ...extra] = git.out(['rev-list', '--parents', '-n', '1', merge, '--']).trim().split(' ');
        if (second === undefined || extra.length > 0) {
            throw new Error(`not a commit with exactly two parents: ${args.merge}`);
        }
        if (!git.isAncestor(second, base)) {
            throw new Error(`the second parent of merge ${args.merge} is not an ancestor of base ${args.base}`);
        }
        if (!git.isAncestor(merge, head)) {
            throw new Error(`merge commit ${merge} is not an ancestor of the head ${head}`);
        }
        scope = { mode: 'merge', head, base, merge, rangeFrom: git.mergeBase(first, second), rangeTo: second, ownedBase: second };
    } else {
        const head = args.head === undefined ? resolveCommit(git, 'HEAD') : resolveRef(git, args.head);
        const missing = Number(git.out(['rev-list', '--count', `${head}..${base}`, '--']).trim());
        if (missing > 0) {
            const from = git.mergeBase(head, base);
            scope = { mode: 'pending', head, base, merge: null, rangeFrom: from, rangeTo: base, ownedBase: from };
        } else {
            const last = findLastMerge(git, head, base);
            scope = last === null
                ? { mode: 'noop', head, base, merge: null, rangeFrom: null, rangeTo: null, ownedBase: null }
                : { mode: 'last-merge', head, base, merge: last.merge, rangeFrom: git.mergeBase(last.first, last.second), rangeTo: last.second, ownedBase: last.second };
        }
    }

    if (since !== null && scope.rangeTo !== null) {
        if (!git.isAncestor(since, scope.rangeTo)) {
            throw new Error(`--since ${args.since} is not an ancestor of the range end ${scope.rangeTo}`);
        }
        scope.rangeFrom = since;
    }

    return scope;
}

// Parses `git log -z --name-status --format=%x01%H`: a \x01-prefixed commit token, then per change
// a status token and one path, or two paths (old, new) for a rename or copy.
function parseLog(output: string): Commit[] {
    const tokens = output.split('\0');
    const commits: Commit[] = [];
    for (let i = 0; i < tokens.length; i++) {
        const token = tokens[i].replace(/^\n/, '');
        if (token === '') {
            continue;
        }
        if (token.startsWith('\x01')) {
            commits.push({ sha: token.slice(1), changes: [] });
            continue;
        }
        const current = commits[commits.length - 1];
        if (current === undefined) {
            throw new Error(`git log output starts with a change before any commit: ${token}`);
        }
        const letter = token[0];
        const renamed = letter === 'R' || letter === 'C';
        const pathIndex = renamed ? i + 2 : i + 1;
        const path = tokens[pathIndex];
        if (path === undefined || path === '') {
            throw new Error(`git log output has no path for the change ${token} of ${current.sha}`);
        }
        if (renamed) {
            const source = tokens[i + 1];
            if (source === undefined || source === '') {
                throw new Error(`git log output has no source path for the change ${token} of ${current.sha}`);
            }
            // Both sides are a rename: neither is an added file, so neither is a reusable surface.
            current.changes.push({ letter: 'R', path: source });
        }
        current.changes.push({ letter: renamed ? 'R' : letter, path });
        i = pathIndex;
    }

    return commits;
}

function rangeCommits(git: Git, from: string, to: string): Commit[] {
    return parseLog(git.out(['log', '--no-merges', '-z', '--name-status', '-M', '--no-color', '--format=%x01%H', `${from}..${to}`, '--']));
}

function ownedFiles(git: Git, ownedBase: string, head: string): string[] {
    return git.out(['diff', '-z', '--name-only', '--no-renames', '--diff-filter=AM', ownedBase, head, '--'])
        .split('\0')
        .filter((path) => path !== '')
        .sort(compareStrings);
}

// The branch name of the head ref, or null when the head is no branch (a commit id, a tag, a detached HEAD).
function headBranch(git: Git, ref: string): string | null {
    const full = git.out(['rev-parse', '--verify', '--symbolic-full-name', '--end-of-options', ref]).trim();
    if (full.startsWith('refs/heads/')) {
        return full.slice('refs/heads/'.length);
    }
    if (!full.startsWith('refs/remotes/')) {
        return null;
    }
    const remoteRef = full.slice('refs/remotes/'.length);
    const remote = git.out(['remote']).split('\n').find((name) => name !== '' && remoteRef.startsWith(`${name}/`));
    if (remote === undefined) {
        throw new Error(`${ref} is the remote-tracking ref ${full} of no configured remote`);
    }

    return remoteRef.slice(remote.length + 1);
}

function gh(executable: string, args: string[], cwd: string): string {
    const run = spawn(executable, args, cwd);
    if (run.status !== 0) {
        throw new Error(`${executable} ${args.join(' ')} failed with exit ${run.status}: ${run.stderr.trim()}`);
    }

    return run.stdout;
}

function ghJson(executable: string, args: string[], cwd: string): unknown {
    const stdout = gh(executable, args, cwd);
    try {
        return JSON.parse(stdout);
    } catch {
        throw new Error(`${executable} ${args.join(' ')} returned no JSON: ${stdout.trim()}`);
    }
}

function collect(args: Args, env: Env, cwd: string): object {
    checkGitVersion(cwd);
    const top = spawn('git', ['rev-parse', '--show-toplevel'], cwd);
    if (top.status !== 0) {
        throw new Error(`not inside a git work tree: ${cwd}`);
    }
    const root = top.stdout.trim();
    const git = gitIn(root);
    const ghExecutable = env.SW_BASE_ADOPTION_GH ?? 'gh';

    const scope = resolveScope(git, args);
    let commits: Commit[] = [];
    if (scope.rangeFrom !== null && scope.rangeTo !== null) {
        commits = rangeCommits(git, scope.rangeFrom, scope.rangeTo);
        if (commits.length === 0) {
            scope.mode = 'noop';
        }
    }
    const owned = scope.mode === 'noop' || scope.ownedBase === null ? [] : ownedFiles(git, scope.ownedBase, scope.head);

    const headRef = args.head ?? (args.merge === undefined ? 'HEAD' : scope.head);
    const branch = headBranch(git, headRef);
    const pr = branch === null
        ? null
        : headPr(branch, ghJson(ghExecutable, ['pr', 'list', '--head', branch, '--state', 'open', '--json', 'number,author,headRefOid'], root), scope.head);
    const viewer = gh(ghExecutable, ['api', 'user', '--jq', '.login'], root).trim();
    if (viewer === '') {
        throw new Error(`${ghExecutable} api user returned no login`);
    }

    return {
        schema: 2,
        scope: {
            mode: scope.mode,
            head: scope.head,
            base: scope.base,
            merge: scope.merge,
            range_from: scope.rangeFrom,
            range_to: scope.rangeTo,
            commit_count: commits.length,
            owned_count: owned.length,
            head_pr: pr,
            viewer,
        },
        owned_files: owned,
        items: buildItems(commits),
    };
}

// Writes the JSON through a temporary file beside the output and renames it into place, so a failed
// write leaves no partial output file; a failed write or rename removes the temporary file and rethrows.
// The exclusive open stays outside the cleanup, so a name collision never removes a file this run did not create.
function writeJson(output: string, input: object): void {
    const temporary = `${output}.${process.pid}.${randomUUID()}.tmp`;
    const fd = openSync(temporary, 'wx');
    try {
        try {
            writeFileSync(fd, `${JSON.stringify(input, null, 2)}\n`);
        } finally {
            closeSync(fd);
        }
        renameSync(temporary, output);
    } catch (error) {
        rmSync(temporary, { force: true });
        throw error;
    }
}

function main(argv: string[], env: Env, cwd: string): number {
    try {
        const args = parseArgs(argv);
        if (args === 'help') {
            process.stdout.write(`usage: ${USAGE}\n`);

            return 0;
        }
        const input = collect(args, env, cwd);
        // Created only after everything is collected, so a failed run leaves no output behind.
        const outDir = args.out === undefined ? mkdtempSync(join(tmpdir(), 'base-adoption-')) : resolve(cwd, args.out);
        mkdirSync(outDir, { recursive: true });
        const output = join(realpathSync(outDir), OUTPUT_FILE);
        writeJson(output, input);
        process.stdout.write(`${output}\n`);

        return 0;
    } catch (error) {
        const message = error instanceof Error ? error.message : String(error);
        if (error instanceof UsageError) {
            process.stderr.write(`error: ${message}\nusage: ${USAGE}\n`);

            return 2;
        }
        process.stderr.write(`error: ${message}\n`);

        return 1;
    }
}

function isEntryPoint(): boolean {
    return process.argv[1] !== undefined && realpathSync(process.argv[1]) === fileURLToPath(import.meta.url);
}

if (isEntryPoint()) {
    process.exitCode = main(process.argv.slice(2), process.env, process.cwd());
}
