/**
 * @sw-package framework
 *
 * Which npm packages ship only CommonJS, for the `vite-8` codemod (`no-vite-8-pitfalls`).
 */

const fs = require('fs');
const path = require('path');

function hasEsmTarget(exports) {
    if (typeof exports === 'string') {
        return /\.mjs$/.test(exports);
    }

    if (Array.isArray(exports)) {
        return exports.some(hasEsmTarget);
    }

    if (exports && typeof exports === 'object') {
        return Object.keys(exports).some((key) => key === 'import' || key === 'module') || Object.values(exports).some(hasEsmTarget);
    }

    return false;
}

/**
 * Whether a package ships only CommonJS according to its `package.json`.
 */
function isCommonJsOnly(manifest) {
    if (manifest.type === 'module' || manifest.module || manifest['jsnext:main'] || manifest.es2015) {
        return false;
    }

    if (typeof manifest.main === 'string' && /\.mjs$/.test(manifest.main)) {
        return false;
    }

    return !hasEsmTarget(manifest.exports);
}

/**
 * The dependencies the Administration declares that ship only CommonJS, read from its installed packages.
 * Type packages are left out: the codemod never looks at them.
 *
 * @param {string} administrationRoot
 * @returns {string[]} Sorted package names.
 */
function commonJsOnlyDependencies(administrationRoot) {
    const { dependencies, devDependencies } = JSON.parse(fs.readFileSync(path.join(administrationRoot, 'package.json'), 'utf8'));

    return Object.keys({ ...devDependencies, ...dependencies })
        .filter((name) => !name.startsWith('@types/'))
        .sort()
        .filter((name) => {
            const manifestPath = path.join(administrationRoot, 'node_modules', name, 'package.json');

            if (!fs.existsSync(manifestPath)) {
                throw new Error(`The Administration declares ${name}, but it is not installed. Run "npm ci" in ${administrationRoot}.`);
            }

            return isCommonJsOnly(JSON.parse(fs.readFileSync(manifestPath, 'utf8')));
        });
}

module.exports = { isCommonJsOnly, commonJsOnlyDependencies };
