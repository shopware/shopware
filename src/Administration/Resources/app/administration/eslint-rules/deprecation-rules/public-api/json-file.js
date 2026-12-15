/**
 * @sw-package framework
 *
 * Reads files for the public API rules. A file is read again once it changed, so an editor that keeps ESLint running
 * sees the change. The files are only read, never written.
 */

const fs = require('fs');

/**
 * A reader of text files by path that returns `derive(<source>, <path>)`, or `null` for a missing file or when
 * `derive` throws.
 */
function cachedFileReader(derive) {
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
                value = derive(fs.readFileSync(file, 'utf8'), file);
            } catch {
                value = null;
            }

            cache.set(file, { mtimeMs, value });
        }

        return cache.get(file).value;
    };
}

/**
 * A reader of JSON files by path that returns `derive(<parsed JSON>)`, or `null` for a missing or broken file.
 */
function cachedJsonReader(derive = (json) => json) {
    return cachedFileReader((source) => derive(JSON.parse(source)));
}

module.exports = {
    cachedFileReader,
    cachedJsonReader,
};
