/**
 * @sw-package framework
 *
 * Writes the checked-in list of the Administration's dependencies that ship only CommonJS.
 *
 *     composer admin:generate-commonjs-dependencies
 *
 * The `vite-8` codemod reads the list for a dependency that is not installed, as in a run outside a Shopware
 * installation. `generate-commonjs-dependencies.spec.ts` fails when the list drifts from the installed packages.
 */

import fs from 'fs';
import path from 'path';
import { commonJsOnlyDependencies } from '../../eslint-rules/deprecation-rules/upgrade-helpers/commonjs-only';

const administrationRoot = path.resolve(__dirname, '../..');

/** @private */
export const LIST_FILE = path.join(administrationRoot, 'eslint-rules/deprecation-rules/no-vite-8-pitfalls.packages.json');
/** @private */
export const REGENERATE_COMMAND = 'composer admin:generate-commonjs-dependencies';

/** @private Serialises the checked-in list. */
export function renderList(): string {
    return `${JSON.stringify({ commonJsOnly: commonJsOnlyDependencies(administrationRoot) }, null, 4)}\n`;
}

function main(): void {
    fs.writeFileSync(LIST_FILE, renderList());
    console.log(`Wrote ${path.relative(administrationRoot, LIST_FILE)}.`);
}

if (require.main === module) {
    main();
}
