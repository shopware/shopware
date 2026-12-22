/**
 * @sw-package framework
 *
 * A file of an extension that calls a deprecated function, for the extension baseline specs. They copy it outside
 * the Administration, where the files of an extension are, and hand it the function.
 *
 * @private
 */
module.exports = function extensionCaller(deprecatedFunction) {
    deprecatedFunction();
};
