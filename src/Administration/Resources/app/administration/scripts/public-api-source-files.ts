/**
 * @package admin
 * @private
 *
 * Which files carry public API. The readers of `scripts/generate-public-api` share what is exported here, so
 * they cannot disagree.
 */

// Fixture components under `_mocks_`/`__fixtures__` and inside split `*.spec/` directories are test
// scaffolding, not shipped public API. Without this the first fixture declaring an extension point
// silently becomes tracked API that the guard then defends forever.
const FIXTURE_PATH_REGEX = /(\/(?:_mocks_|__fixtures__)\/|\.spec\/)/;

const isSourceFile = (extensionRegex: RegExp) => (filePath: string) =>
    extensionRegex.test(filePath) && !FIXTURE_PATH_REGEX.test(filePath);

/**
 * The snippet folders of the Administration that the server-side `SnippetFinder` loads, as its
 * `addShopwareCorePaths` writes them. It reads them recursively.
 */
export const SNIPPET_FOLDERS = [
    'src/app/snippet',
    'src/module/*/snippet',
    'src/app/component/*/*/snippet',
] as const;

/**
 * The English snippets of a folder in the order the `SnippetFinder` merges them for `en-GB`, so a key of the last
 * file wins.
 */
export const ENGLISH_SNIPPET_FILES = [
    'en.json',
    'en-GB.json',
] as const;

/** The file of a snippet folder with the markers of its keys, which the `SnippetFinder` never loads. */
export const SNIPPET_MARKER_FILE = 'deprecated.json';

const SNIPPET_FILE_NAMES = [
    ...ENGLISH_SNIPPET_FILES,
    SNIPPET_MARKER_FILE,
];

const SNIPPET_FILE_REGEX = new RegExp(
    `^(${SNIPPET_FOLDERS.map((folder) => folder.replaceAll('*', '[^/]+')).join('|')})/(?:.+/)?(?:${SNIPPET_FILE_NAMES.join(
        '|',
    ).replaceAll('.', '\\.')})$`,
);

/**
 * The snippet folder of `SNIPPET_FOLDERS` that holds the file, `null` for a file that is no snippet file of the
 * snapshot.
 */
export function snippetFolderOf(filePath: string): string | null {
    return FIXTURE_PATH_REGEX.test(filePath) ? null : (SNIPPET_FILE_REGEX.exec(filePath)?.[1] ?? null);
}

const isScriptOrTemplateFile = isSourceFile(/(?<!\.spec|\.d)\.(?:js|ts|vue|html\.twig)$/);

/**
 * Every shipped file that can declare public API: scripts, SFCs and Twig templates without specs and
 * declaration files, and the snippet files.
 */
export const isPublicApiSourceFile = (filePath: string) =>
    isScriptOrTemplateFile(filePath) || snippetFolderOf(filePath) !== null;

/**
 * A native setup SFC declares its blocks as `<sw-block name="...">` and keeps its markup in the
 * `.vue` template instead of a `.html.twig`, so a twig-only scan reports every block and position
 * identifier of a converted component as removed public API.
 */
export const isTemplateSourceFile = isSourceFile(/\.(html\.twig|vue)$/);
