/**
 * @sw-package framework
 *
 * Tells which code a spec of the Administration tests: the code in its home directory.
 */

/**
 * The directory of the code a spec tests, as a path like the deprecation index writes it: the spec's own directory,
 * or for a split spec in `<name>.spec/`, the directory that holds that folder.
 *
 * @example
 * specHomeDirectory('src/module/sw-order/page/sw-order-list/sw-order-list.spec/filters.spec.js');
 * // 'src/module/sw-order/page/sw-order-list'
 */
function specHomeDirectory(file) {
    const directories = file.split('/').slice(0, -1);
    const specFolder = directories.findIndex((directory) => directory.endsWith('.spec'));

    return (specFolder === -1 ? directories : directories.slice(0, specFolder)).join('/');
}

/**
 * The directory of a path like the deprecation index writes it, like `src/app/sw-example` for its `index.js`.
 */
function directoryOf(file) {
    return file.split('/').slice(0, -1).join('/');
}

module.exports = {
    specHomeDirectory,
    directoryOf,
};
