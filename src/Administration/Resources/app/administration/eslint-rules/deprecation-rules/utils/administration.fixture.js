/**
 * @sw-package framework
 *
 * Writes a small Administration with its own public API snapshot for the specs of code that reads the deprecation
 * index. A test that names a file below it as its `filename` reads this snapshot instead of the real one.
 */

const fs = require('fs');
const os = require('os');
const path = require('path');

/**
 * A text block of a snapshot report, as `composer admin:generate-public-api` writes one per unit.
 */
function report(lines) {
    return `# Unit\n\n\`\`\`text\n${lines.join('\n')}\n\`\`\`\n`;
}

/**
 * Writes `files`, by path below the root, into a new temporary folder whose name starts with `prefix`, and returns
 * that folder. Remove it in the `afterAll()` of the spec.
 */
function writeAdministration(files, prefix) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), prefix));

    Object.entries(files).forEach(([file, content]) => {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.writeFileSync(path.join(root, file), content);
    });

    return root;
}

module.exports = { report, writeAdministration };
