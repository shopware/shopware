/**
 * Auto-apply major-test labels for major feature flags and acceptance spec changes.
 *
 * Detection is registry-driven: every version-shaped flag or flag with a versioned `major` in
 * `src/Core/Framework/Resources/config/packages/feature.yaml` counts, read from the
 * PR's own head so flags added by the PR itself are covered. Every consuming
 * construct (`Feature::isActive`, `skipTestIf(In)Active`, `withFeatureEnabled/Disabled`,
 * `#[DisabledFeatures]`, `triggerDeprecationOrThrow`) quotes the flag name, so one
 * quoted-name pattern covers them all.
 *
 * Beyond flag names, any `6.x.y` version string in a changed line counts: it covers
 * `@deprecated tag:v6.9.0` annotations and the BC-change attributes
 * (`#[ReturnTypeNarrowing(version: 'v6.8.0', ...)]`) alike — the three constructs
 * use three different version formats, so the shared digits are the one stable
 * signal. The imprecision is accepted: mentioning a version in changed code is a
 * good-enough reason to run the major matrix. Markdown is not code: release notes,
 * upgrade guides and ADRs quote flag names and versions all the time without changing
 * major behaviour, so `.md` files never count, the same definition of docs-only the
 * `markdown-only-changes` action uses.
 *
 * The PHP arm retains that repository-wide marker detection, except for the Administration and
 * Storefront app folders: PHP reads only their source and test files, so their tooling scripts,
 * fixtures and package files never count. The JavaScript
 * Jest arm uses the same markers only in Administration and Storefront source and test files;
 * a feature-registry change enables both arms because it changes both baselines.
 * A change to the Jest deprecation baseline enables the Jest arm, so the major run checks the
 * usages it lists for that run.
 * Acceptance spec changes enable the ATS arm, using the same paths as
 * acceptance-tests-changed; fixtures, tasks and dependency-only changes do not.
 */

export const FEATURE_REGISTRY_PATH = 'src/Core/Framework/Resources/config/packages/feature.yaml';
export const ADMINISTRATION_APP_PATH = 'src/Administration/Resources/app/administration/';
export const ADMINISTRATION_SOURCE_PATH = `${ADMINISTRATION_APP_PATH}src/`;
export const ADMINISTRATION_TEST_PATH = `${ADMINISTRATION_APP_PATH}test/`;
const STOREFRONT_APP_PATH = 'src/Storefront/Resources/app/storefront/';
export const ADMINISTRATION_DEPRECATION_BASELINE_PATH = `${ADMINISTRATION_SOURCE_PATH}core/deprecation-baseline.json`;

type PullRequestLabel = {
    name: string;
};

type PullRequestDetectionContext = {
    eventName: string;
    repo: {
        owner: string;
        repo: string;
    };
    payload: {
        action: string;
        pull_request: {
            head: {
                repo: {
                    full_name: string;
                };
            };
            labels?: PullRequestLabel[];
        };
    };
};

type PullRequestContext = PullRequestDetectionContext & {
    payload: {
        action: string;
        pull_request: {
            number: number;
            head: {
                sha: string;
                repo: {
                    full_name: string;
                };
            };
            labels?: PullRequestLabel[];
        };
    };
};

export type PullRequestFile = {
    filename: string;
    patch?: string;
};

type ListFilesOptions = {
    owner: string;
    repo: string;
    pull_number: number;
    per_page: number;
};

export type PullRequestDiffClient = {
    paginate(
        route: (options: ListFilesOptions) => Promise<{ data: PullRequestFile[] }>,
        options: ListFilesOptions,
    ): Promise<PullRequestFile[]>;
    rest: {
        pulls: {
            get(options: {
                owner: string;
                repo: string;
                pull_number: number;
                mediaType: { format: 'diff' };
            }): Promise<{ data: unknown }>;
            listFiles(options: ListFilesOptions): Promise<{ data: PullRequestFile[] }>;
        };
    };
};

type GitHubRestClient = PullRequestDiffClient & {
    rest: {
        repos: {
            getContent(options: {
                owner: string;
                repo: string;
                path: string;
                ref: string;
                mediaType: { format: 'raw' };
            }): Promise<{ data: unknown }>;
        };
        issues: {
            addLabels(options: { owner: string; repo: string; issue_number: number; labels: string[] }): Promise<unknown>;
        };
    };
};

type CoreLogger = {
    info(message: string): void;
    warning(message: string): void;
};

type DetectionToolkit = {
    github: GitHubRestClient;
    core: CoreLogger;
    context: PullRequestContext;
};

type LabelToolkit = {
    github: GitHubRestClient;
    context: PullRequestContext;
};

type DiffFileSection = {
    path: string;
    section: string;
};

export type MajorTestArms = {
    php: boolean;
    js: boolean;
    acceptance: boolean;
};

// All run conditions beyond the workflow-level `if: github.event_name == 'pull_request'`
// live here so they are unit-testable instead of being an untestable YAML expression.
export function shouldDetect(context: PullRequestDetectionContext): boolean {
    if (context.eventName !== 'pull_request_target') {
        return false;
    }

    if (context.payload.action !== 'opened' && context.payload.action !== 'synchronize') {
        return false;
    }

    // fork PRs included: pull_request_target runs base code only and reads the head as data
    const labels = (context.payload.pull_request.labels ?? []).map((label) => label.name);

    return (
        !labels.includes('major-tests') &&
        ['major-php', 'major-js', 'major-acceptance'].some((label) => !labels.includes(label))
    );
}

export function parseMajorFlags(registryYaml: string): string[] {
    const majorFlags: string[] = [];
    let currentFlag: string | null = null;

    for (const line of registryYaml.split('\n')) {
        const name = line.match(/^\s*-\s*name:\s*(\S+)/);
        if (name) {
            currentFlag = name[1];
            if (/^v\d+\.\d+\.0\.0$/i.test(currentFlag)) {
                majorFlags.push(currentFlag);
            }
        } else if (currentFlag && /^\s*major:\s*v\d+\.\d+\.0\.0\b/i.test(line)) {
            majorFlags.push(currentFlag);
            currentFlag = null;
        }
    }

    return majorFlags;
}

/**
 * Tooling and workflow code quotes flag names without changing major behavior,
 * so changes under .github/ never count as a hit.
 */
export const EXCLUDED_PATH_PREFIX = '.github/';

/**
 * Same definition as the `markdown-only-changes` action: a Markdown file, whatever its folder.
 */
export function isMarkdownFile(path: string): boolean {
    return /\.md$/i.test(path);
}

const JS_APP_PATHS = [ADMINISTRATION_APP_PATH, STOREFRONT_APP_PATH];

/**
 * PHP reads snippets, styles and the entity schema mock from `src/` and `test/` of the two
 * JavaScript apps, nothing else in them.
 */
function isJsAppFileOutsidePhpReach(path: string): boolean {
    const app = JS_APP_PATHS.find((appPath) => path.startsWith(appPath));

    return app !== undefined && !path.startsWith(`${app}src/`) && !path.startsWith(`${app}test/`);
}

export function splitDiffByFile(diff: string): DiffFileSection[] {
    return diff
        .split(/^diff --git /m)
        .slice(1)
        .map((section) => {
            const path = section.match(/^a\/\S+ b\/(\S+)/);

            return { path: path ? path[1] : '', section };
        });
}

export function hasMajorMarkers(diff: string, majorFlags: string[]): boolean {
    const files = splitDiffByFile(diff).filter(
        ({ path }) => !path.startsWith(EXCLUDED_PATH_PREFIX) && !isMarkdownFile(path) && !isJsAppFileOutsidePhpReach(path),
    );

    if (files.some(({ path }) => path === FEATURE_REGISTRY_PATH)) {
        return true;
    }

    // added or removed lines only — deleting a legacy flag branch is a major-behavior change too
    const changedLines = files.flatMap(({ section }) => section.split('\n').filter((line) => /^[+-][^+-]/.test(line)));

    if (changedLines.length === 0) {
        return false;
    }

    const escaped = majorFlags.map((flag) => flag.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    const markers = [
        new RegExp(`['"](${escaped.join('|')})['"]`),
        // any 6.x.y version string: @deprecated tag:v6.9.0, BC attributes (version: 'v6.8.0'), ...
        /6\.\d+\.\d/,
    ];

    return changedLines.some((line) => markers.some((marker) => marker.test(line)));
}

export function hasMajorJsMarkers(diff: string, majorFlags: string[]): boolean {
    const files = splitDiffByFile(diff);

    if (files.some(({ path }) => path === FEATURE_REGISTRY_PATH || path === ADMINISTRATION_DEPRECATION_BASELINE_PATH)) {
        return true;
    }

    const jsFiles = files.filter(
        ({ path }) =>
            (path.startsWith(ADMINISTRATION_SOURCE_PATH) ||
                path.startsWith(ADMINISTRATION_TEST_PATH) ||
                path.startsWith(`${STOREFRONT_APP_PATH}src/`) ||
                path.startsWith(`${STOREFRONT_APP_PATH}test/`)) &&
            !isMarkdownFile(path),
    );
    const changedLines = jsFiles.flatMap(({ section }) => section.split('\n').filter((line) => /^[+-][^+-]/.test(line)));

    if (changedLines.length === 0) {
        return false;
    }

    const escaped = majorFlags.map((flag) => flag.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    const markers = [
        new RegExp(`['"](${escaped.join('|')})['"]`),
        /6\.\d+\.\d/,
    ];

    return changedLines.some((line) => markers.some((marker) => marker.test(line)));
}

export function hasAcceptanceTestChanges(diff: string): boolean {
    return splitDiffByFile(diff).some(({ path }) => /^tests\/acceptance\/tests\/(?:.*\/)?[^/]+\.spec\.ts$/.test(path));
}

export function labelsForMajorTestArms(arms: MajorTestArms, existingLabels: PullRequestLabel[] = []): string[] {
    const existing = new Set(existingLabels.map((label) => label.name));

    return [
        arms.php && !existing.has('major-php') ? 'major-php' : null,
        arms.js && !existing.has('major-js') ? 'major-js' : null,
        arms.acceptance && !existing.has('major-acceptance') ? 'major-acceptance' : null,
    ].filter((label): label is string => label !== null);
}

/** GitHub answers 406 `too_large` once a diff passes 300 files or 20,000 lines. */
export function isDiffTooLarge(error: unknown): boolean {
    const requestError = error as
        | {
              status?: number;
              response?: { data?: { errors?: Array<{ field?: string; code?: string }> } };
          }
        | undefined;

    return (
        requestError?.status === 406 &&
        (requestError.response?.data?.errors ?? []).some((entry) => entry.field === 'diff' && entry.code === 'too_large')
    );
}

/**
 * Rebuilds a unified diff from the files endpoint, in the shape `splitDiffByFile` reads.
 * GitHub omits the patch of a single oversized file; that file still counts for path matches.
 */
export function diffFromFiles(files: PullRequestFile[]): string {
    return files
        .map(
            ({ filename, patch }) =>
                `diff --git a/${filename} b/${filename}\n--- a/${filename}\n+++ b/${filename}\n${patch ?? ''}`,
        )
        .join('\n');
}

type DiffRequest = {
    github: PullRequestDiffClient;
    core: Pick<CoreLogger, 'warning'>;
    context: {
        repo: { owner: string; repo: string };
        payload: { pull_request: { number: number } };
    };
};

/** The files endpoint stops at 3,000 files. */
const FILES_ENDPOINT_LIMIT = 3000;

/** `complete` is false once a file's lines went unseen, so a missing marker proves nothing. */
export async function fetchPullRequestDiff({
    github,
    core,
    context,
}: DiffRequest): Promise<{ diff: string; complete: boolean }> {
    const pullRequest = {
        owner: context.repo.owner,
        repo: context.repo.repo,
        pull_number: context.payload.pull_request.number,
    };

    try {
        const { data } = await github.rest.pulls.get({ ...pullRequest, mediaType: { format: 'diff' } });

        return { diff: String(data), complete: true };
    } catch (error) {
        if (!isDiffTooLarge(error)) {
            throw error;
        }
    }

    const files = await github.paginate(github.rest.pulls.listFiles, { ...pullRequest, per_page: 100 });
    const withoutPatch = files.filter(({ patch }) => patch === undefined).length;
    core.warning(
        `diff too large, read ${files.length} file(s) through the files endpoint instead` +
            (withoutPatch > 0 ? `; ${withoutPatch} without a patch are matched by path only` : ''),
    );

    return { diff: diffFromFiles(files), complete: withoutPatch === 0 && files.length < FILES_ENDPOINT_LIMIT };
}

export async function fetchDiff(request: DiffRequest): Promise<string> {
    return (await fetchPullRequestDiff(request)).diff;
}

export async function detectMajorTestArms({ github, core, context }: DetectionToolkit): Promise<MajorTestArms> {
    if (!shouldDetect(context)) {
        core.info('skipping major-flag detection: event or existing labels rule it out');

        return { php: false, js: false, acceptance: false };
    }

    const { data: registry } = await github.rest.repos.getContent({
        owner: context.repo.owner,
        repo: context.repo.repo,
        path: FEATURE_REGISTRY_PATH,
        ref: context.payload.pull_request.head.sha,
        mediaType: { format: 'raw' },
    });

    const majorFlags = parseMajorFlags(String(registry));

    const diff = await fetchDiff({ github, core, context });

    const arms = {
        php: hasMajorMarkers(diff, majorFlags),
        js: hasMajorJsMarkers(diff, majorFlags),
        acceptance: hasAcceptanceTestChanges(diff),
    };
    core.info(
        arms.php || arms.js || arms.acceptance
            ? `major tests selected (${majorFlags.length} registered major flags; php=${arms.php}; js=${arms.js}; acceptance=${arms.acceptance})`
            : 'no major markers in the diff',
    );

    return arms;
}

// Expects a token able to trigger the `labeled` workflow run.
export async function addMajorTestLabels({ github, context, labels }: LabelToolkit & { labels: string[] }): Promise<void> {
    await github.rest.issues.addLabels({
        owner: context.repo.owner,
        repo: context.repo.repo,
        issue_number: context.payload.pull_request.number,
        labels,
    });
}
