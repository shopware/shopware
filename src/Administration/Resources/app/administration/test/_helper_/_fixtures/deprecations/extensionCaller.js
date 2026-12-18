/**
 * @sw-package framework
 *
 * A file of an extension that uses the deprecated `oldFunction()`, for the extension baseline specs. They copy it
 * outside the Administration, where the files of an extension are, so it loads `oldFunction()` by its bare path.
 *
 * @private
 */
module.exports = function extensionCaller() {
    require('test/_helper_/_fixtures/deprecations/oldFunction').default();
};
