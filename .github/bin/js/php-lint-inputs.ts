/**
 * Decides whether the `PHP lint` and `PHPStan` jobs of `php.yml` can be skipped.
 *
 * `PHP lint`, for a pull request or a merge queue entry: the job reads PHP files (code style, dependency
 * analyser), the `composer.json` files (version sync) and the snippet files with their allow list
 * `snippet-validation.json` (snippet validation). A change to none of them cannot change its result.
 *
 * `PHPStan`, for a pull request only: its rules and the container it builds read more than PHP files, so the
 * rule is the other way round and names the few places it certainly never reads, see isPhpstanInput().
 * The merge queue always runs it, as the last check before the base branch.
 *
 * Every doubt keeps the jobs running: another event, a failed or truncated file list, an empty one.
 */

/** The pulls.listFiles API silently stops at 3000 files. */
const FILE_LIST_LIMIT = 3000;

/** The compare API lists at most 300 files of a comparison. */
const COMPARE_FILE_LIMIT = 300;

export type ChangedFile = { filename: string; previous_filename?: string };

type ListFilesOptions = { owner: string; repo: string; pull_number: number; per_page: number };

type CompareOptions = { owner: string; repo: string; basehead: string };

type GitHub = {
    paginate(method: unknown, options: ListFilesOptions): Promise<ChangedFile[]>;
    rest: {
        pulls: { listFiles: unknown };
        repos: { compareCommitsWithBasehead(options: CompareOptions): Promise<{ data: { files?: ChangedFile[] } }> };
    };
};

type Context = {
    eventName: string;
    repo: { owner: string; repo: string };
    payload: {
        pull_request?: { number: number; changed_files: number };
        merge_group?: { base_sha: string; head_sha: string };
    };
};

type Core = {
    setOutput(name: string, value: string): void;
    info(message: string): void;
    warning(message: string): void;
};

export function isLintInput(path: string): boolean {
    return (
        path.endsWith('.php') ||
        path === 'composer.json' ||
        path.endsWith('/composer.json') ||
        path.includes('/snippet/') ||
        path === 'snippet-validation.json' ||
        path === '.github/workflows/php.yml' ||
        path === '.github/bin/js/php-lint-inputs.ts'
    );
}

/** Places PHPStan never reads, apart from the PHP files and PHPSTAN_READ_FILES in them. */
const PHPSTAN_UNREAD_PREFIXES = [
    'src/Administration/Resources/app/',
    'src/Storefront/Resources/app/',
    'src/Storefront/Resources/views/',
    'src/Storefront/Resources/snippet/',
    'tests/acceptance/',
    '.github/',
];

const PHPSTAN_READ_FILES = [
    // read by AclValidPermissionsHelper
    'src/Administration/Resources/app/administration/test/_mocks_/entity-schema.json',
    '.github/workflows/php.yml',
    '.github/bin/js/php-lint-inputs.ts',
];

export function isPhpstanInput(path: string): boolean {
    if (path.endsWith('.php') || PHPSTAN_READ_FILES.includes(path)) {
        return true;
    }

    return !(path.endsWith('.md') || PHPSTAN_UNREAD_PREFIXES.some((prefix) => path.startsWith(prefix)));
}

/** A renamed file counts with both names: `Foo.php` renamed to `Foo.txt` still removes a PHP file. */
export function changedLintInputs(files: readonly ChangedFile[]): string[] {
    return files
        .flatMap((file) => [file.filename, file.previous_filename])
        .filter((path): path is string => path !== undefined && isLintInput(path));
}

export async function detectPhpLintSkip({
    github,
    core,
    context,
}: {
    github: GitHub;
    core: Core;
    context: Context;
}): Promise<void> {
    const files = await listChangedFiles(github, core, context);

    core.setOutput('skip_lint', String(files !== null && noLintInput(core, files)));
    core.setOutput(
        'skip_phpstan',
        String(files !== null && context.eventName === 'pull_request' && noPhpstanInput(core, files)),
    );
}

/** The changed files, or null when they cannot be listed reliably. */
async function listChangedFiles(github: GitHub, core: Core, context: Context): Promise<ChangedFile[] | null> {
    if (context.eventName === 'merge_group') {
        return listMergeGroupFiles(github, core, context);
    }

    const pullRequest = context.payload.pull_request;
    if (context.eventName !== 'pull_request' || pullRequest === undefined) {
        core.info(`PHP lint and PHPStan run: the event is "${context.eventName}", not a pull request.`);

        return null;
    }

    if (pullRequest.changed_files === 0 || pullRequest.changed_files >= FILE_LIST_LIMIT) {
        core.info(`PHP lint and PHPStan run: ${pullRequest.changed_files} changed files cannot be listed reliably.`);

        return null;
    }

    let files: ChangedFile[];
    try {
        files = await github.paginate(github.rest.pulls.listFiles, {
            ...context.repo,
            pull_number: pullRequest.number,
            per_page: 100,
        });
    } catch (error) {
        core.warning(`PHP lint and PHPStan run: the changed files could not be listed (${String(error)}).`);

        return null;
    }

    if (files.length !== pullRequest.changed_files) {
        core.info(`PHP lint and PHPStan run: ${files.length} of ${pullRequest.changed_files} changed files were listed.`);

        return null;
    }

    return files;
}

/**
 * A merge queue entry is tested on a commit that holds the entries ahead of it as well, so its changes are the
 * comparison of that commit with the base branch, not the files of its own pull request.
 */
async function listMergeGroupFiles(github: GitHub, core: Core, context: Context): Promise<ChangedFile[] | null> {
    const mergeGroup = context.payload.merge_group;
    if (mergeGroup === undefined) {
        core.info('PHP lint and PHPStan run: the merge group event carries no commits to compare.');

        return null;
    }

    let files: ChangedFile[] | undefined;
    try {
        const { data } = await github.rest.repos.compareCommitsWithBasehead({
            ...context.repo,
            basehead: `${mergeGroup.base_sha}...${mergeGroup.head_sha}`,
        });
        files = data.files;
    } catch (error) {
        core.warning(`PHP lint and PHPStan run: the merge group could not be compared with its base (${String(error)}).`);

        return null;
    }

    if (files === undefined || files.length === 0 || files.length >= COMPARE_FILE_LIMIT) {
        core.info(`PHP lint and PHPStan run: ${files?.length ?? 0} changed files cannot be listed reliably.`);

        return null;
    }

    return files;
}

function noLintInput(core: Core, files: readonly ChangedFile[]): boolean {
    const inputs = changedLintInputs(files);
    if (inputs.length > 0) {
        core.info(`PHP lint runs: ${inputs.length} changed lint inputs, for example ${inputs[0]}.`);

        return false;
    }

    core.info(`PHP lint is skipped: none of the ${files.length} changed files is read by the job.`);

    return true;
}

function noPhpstanInput(core: Core, files: readonly ChangedFile[]): boolean {
    const inputs = files
        .flatMap((file) => [file.filename, file.previous_filename])
        .filter((path): path is string => path !== undefined && isPhpstanInput(path));
    if (inputs.length > 0) {
        core.info(`PHPStan runs: ${inputs.length} changed files it may read, for example ${inputs[0]}.`);

        return false;
    }

    core.info(`PHPStan is skipped: it reads none of the ${files.length} changed files.`);

    return true;
}
