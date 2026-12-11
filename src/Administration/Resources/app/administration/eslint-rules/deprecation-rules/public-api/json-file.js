/**
 * @sw-package framework
 *
 * Reads JSON files for the public API rules. A file is read again once it changed, so an editor that keeps ESLint
 * running sees a new setup run. The files are only read, never written.
 */

const fs = require('fs');

/**
 * A reader of JSON files by path that returns `derive(<parsed JSON>)`, or `null` for a missing or broken file.
 */
function cachedJsonReader(derive = (json) => json) {
    const cache = new Map();

    return (file) => {
        let mtimeMs;

        try {
            mtimeMs = fs.statSync(file).mtimeMs;
        } catch {
            return null;
        }

        if (cache.get(file)?.mtimeMs !== mtimeMs) {
            let value;

            try {
                value = derive(JSON.parse(fs.readFileSync(file, 'utf8')));
            } catch {
                value = null;
            }

            cache.set(file, { mtimeMs, value });
        }

        return cache.get(file).value;
    };
}

module.exports = {
    cachedJsonReader,
};
