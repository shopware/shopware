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
 * Every shipped file that can declare public API: scripts, SFCs and Twig templates without specs and
 * declaration files.
 */
export const isPublicApiSourceFile = isSourceFile(/(?<!\.spec|\.d)\.(?:js|ts|vue|html\.twig)$/);

/**
 * A native setup SFC declares its blocks as `<sw-block name="...">` and keeps its markup in the
 * `.vue` template instead of a `.html.twig`, so a twig-only scan reports every block and position
 * identifier of a converted component as removed public API.
 */
export const isTemplateSourceFile = isSourceFile(/\.(html\.twig|vue)$/);
